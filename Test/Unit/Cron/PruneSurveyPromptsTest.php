<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Cron;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Ordo\Automation\Cron\PruneSurveyPrompts;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class PruneSurveyPromptsTest extends TestCase
{
    use MakesCronRunLoggerTrait;
    use MakesBatchedRowDeleterTrait;

    public function testExecuteDeletesRespondedExpiredAndStaleDeliveredRowsInBatchesAndLogs(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')->with(
            'Ordo_Automation: pruned 3 responded, 2 expired-undelivered and 1 stale delivered-unanswered survey prompts.'
        );

        $conditions = [];
        $select = $this->createMock(Select::class);
        $select->expects(self::once())->method('from')
            ->with(['newer' => 'p_ordo_survey_prompt'], self::anything())->willReturnSelf();
        $select->method('where')->willReturnCallback(
            static function (string $condition) use (&$conditions, $select): Select {
                $conditions[] = $condition;

                return $select;
            }
        );
        $select->method('assemble')->willReturn('SELECT newer');
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(static fn (string $t): string => 'p_' . $t);

        (new PruneSurveyPrompts(
            $this->makeBatchedRowDeleter([3, 2, 1], 55),
            $this->makeCronRunLogger($logger),
            $resourceConnection
        ))->execute();

        self::assertSame([
            'newer.customer_id = p_ordo_survey_prompt.customer_id',
            'newer.question = p_ordo_survey_prompt.question',
            'newer.question_type <=> p_ordo_survey_prompt.question_type',
            'newer.responded_at > p_ordo_survey_prompt.responded_at',
        ], $conditions);

        self::assertCount(3, $this->deleteCalls);

        [$table, $where, $deadline] = $this->deleteCalls[0];
        self::assertSame('ordo_survey_prompt', $table);
        self::assertSame([0, 'responded_at < ?', 1], array_keys($where));
        self::assertSame('responded_at IS NOT NULL', $where[0]);
        self::assertDateNear(strtotime('-24 hours'), $where['responded_at < ?']);
        self::assertSame('(p_ordo_survey_prompt.customer_id IS NULL OR EXISTS (SELECT newer))', $where[1]);
        self::assertSame(55, $deadline);

        [$table, $where, $deadline] = $this->deleteCalls[1];
        self::assertSame('ordo_survey_prompt', $table);
        self::assertSame([0, 1, 2, 'expires_at < ?'], array_keys($where));
        self::assertSame(['responded_at IS NULL', 'delivered_at IS NULL', 'expires_at IS NOT NULL'], [
            $where[0],
            $where[1],
            $where[2],
        ]);
        self::assertDateNear(time(), $where['expires_at < ?']);
        self::assertSame(55, $deadline);

        [$table, $where, $deadline] = $this->deleteCalls[2];
        self::assertSame('ordo_survey_prompt', $table);
        self::assertSame([0, 1, 'delivered_at < ?'], array_keys($where));
        self::assertSame('responded_at IS NULL', $where[0]);
        self::assertSame('delivered_at IS NOT NULL', $where[1]);
        self::assertDateNear(strtotime('-24 hours'), $where['delivered_at < ?']);
        self::assertSame(55, $deadline);
    }
}
