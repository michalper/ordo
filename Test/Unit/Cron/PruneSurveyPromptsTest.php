<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Cron;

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

        (new PruneSurveyPrompts($this->makeBatchedRowDeleter([3, 2, 1], 55), $this->makeCronRunLogger($logger)))
            ->execute();

        self::assertCount(3, $this->deleteCalls);

        [$table, $where, $deadline] = $this->deleteCalls[0];
        self::assertSame('ordo_survey_prompt', $table);
        self::assertSame([0, 'responded_at < ?'], array_keys($where));
        self::assertSame('responded_at IS NOT NULL', $where[0]);
        self::assertDateNear(strtotime('-24 hours'), $where['responded_at < ?']);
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
