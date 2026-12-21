<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Cron;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Ordo\Automation\Cron\PruneCampaignOutcomeLog;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\Cron\RunTimeBudget;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class PruneCampaignOutcomeLogTest extends TestCase
{
    use MakesCronRunLoggerTrait;

    /** @var list<array{0: string, 1: array<int, mixed>}> */
    private array $selectCalls = [];

    /**
     * Two batches: a full one of 1000 and a last one of 3. Each batch's rows are counted into the
     * rollup per campaign, variant (null as '') and holdout flag, then deleted by id, inside one
     * transaction.
     */
    public function testMovesOldUnconvertedSendsIntoTheRollupBatchByBatch(): void
    {
        $first = [];
        for ($id = 1; $id <= 1000; $id++) {
            $first[] = [
                'entity_id' => (string) $id,
                'campaign_id' => $id <= 600 ? '5' : '7',
                'variant' => $id <= 400 ? 'a' : null,
                'is_holdout' => $id > 900 ? '1' : '0',
            ];
        }
        $second = [
            ['entity_id' => '1001', 'campaign_id' => '5', 'variant' => 'a', 'is_holdout' => '0'],
            ['entity_id' => '1002', 'campaign_id' => '5', 'variant' => 'a', 'is_holdout' => '0'],
            ['entity_id' => '1003', 'campaign_id' => '9', 'variant' => null, 'is_holdout' => '0'],
        ];

        $connection = $this->makeConnection([$first, $second]);
        $upserts = [];
        $connection->expects(self::exactly(2))->method('insertOnDuplicate')->willReturnCallback(
            static function (string $table, array $rows, array $fields) use (&$upserts): int {
                self::assertSame('ordo_campaign_outcome_rollup', $table);
                self::assertSame('sent + VALUES(sent)', (string) $fields['sent']);
                $upserts[] = $rows;

                return count($rows);
            }
        );
        $deleted = [];
        $connection->expects(self::exactly(2))->method('delete')->willReturnCallback(
            static function (string $table, array $where) use (&$deleted): int {
                self::assertSame('ordo_campaign_outcome_log', $table);
                $deleted[] = $where['entity_id IN (?)'];

                return count($where['entity_id IN (?)']);
            }
        );
        $connection->expects(self::exactly(2))->method('beginTransaction');
        $connection->expects(self::exactly(2))->method('commit');
        $connection->expects(self::never())->method('rollBack');

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')
            ->with('Ordo_Automation: pruned 1003 campaign sends with no order older than 365 days.');

        $this->makeCron($connection, $logger)->execute();

        self::assertSame([
            ['campaign_id' => 5, 'variant' => 'a', 'is_holdout' => 0, 'sent' => 400],
            ['campaign_id' => 5, 'variant' => '', 'is_holdout' => 0, 'sent' => 200],
            ['campaign_id' => 7, 'variant' => '', 'is_holdout' => 0, 'sent' => 300],
            ['campaign_id' => 7, 'variant' => '', 'is_holdout' => 1, 'sent' => 100],
        ], $upserts[0]);
        self::assertSame([
            ['campaign_id' => 5, 'variant' => 'a', 'is_holdout' => 0, 'sent' => 2],
            ['campaign_id' => 9, 'variant' => '', 'is_holdout' => 0, 'sent' => 1],
        ], $upserts[1]);
        self::assertSame(array_column($first, 'entity_id'), $deleted[0]);
        self::assertSame(['1001', '1002', '1003'], $deleted[1]);

        // Only rows older than the retention that never converted, oldest first, locked.
        self::assertSame(
            ['ordo_campaign_outcome_log', ['entity_id', 'campaign_id', 'variant', 'is_holdout']],
            $this->selectCalls[0][1]
        );
        self::assertSame('sent_at < ?', $this->selectCalls[1][1][0]);
        self::assertEqualsWithDelta(strtotime('-365 days'), strtotime((string) $this->selectCalls[1][1][1]), 5);
        self::assertSame(['where', ['acted_at IS NULL', null]], $this->selectCalls[2]);
        self::assertSame(['order', ['sent_at']], $this->selectCalls[3]);
        self::assertSame(['limit', [1000]], $this->selectCalls[4]);
        self::assertSame(['forUpdate', [true]], $this->selectCalls[5]);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testStopsAfterAFullBatchOnceTheTimeIsUp(): void
    {
        $full = array_map(
            static fn (int $id): array => [
                'entity_id' => $id,
                'campaign_id' => 5,
                'variant' => null,
                'is_holdout' => 0,
            ],
            range(1, 1000)
        );
        $connection = $this->makeConnection([$full, $full]);
        $connection->expects(self::once())->method('commit');

        $budget = $this->createMock(RunTimeBudget::class);
        $budget->expects(self::once())->method('deadline')->with(120)->willReturn(1000);
        $budget->expects(self::once())->method('isPast')->with(1000)->willReturn(true);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')->with(
            'Ordo_Automation: pruned 1000 campaign sends with no order older than 365 days, continuing next run.'
        );

        $this->makeCron($connection, $logger, $budget)->execute();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testNothingToPruneWritesNothing(): void
    {
        $connection = $this->makeConnection([[]]);
        $connection->expects(self::never())->method('insertOnDuplicate');
        $connection->expects(self::never())->method('delete');
        $connection->expects(self::once())->method('commit');

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')
            ->with('Ordo_Automation: pruned 0 campaign sends with no order older than 365 days.');

        $this->makeCron($connection, $logger)->execute();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testAFailedBatchIsRolledBackAndRethrown(): void
    {
        $connection = $this->makeConnection([
            [['entity_id' => 1, 'campaign_id' => 5, 'variant' => null, 'is_holdout' => 0]],
        ]);
        $connection->method('insertOnDuplicate')->willThrowException(new \RuntimeException('db down'));
        $connection->expects(self::never())->method('delete');
        $connection->expects(self::never())->method('commit');
        $connection->expects(self::once())->method('rollBack');

        $this->expectExceptionMessage('db down');

        $this->makeCron($connection, $this->createStub(LoggerInterface::class))->execute();
    }

    /**
     * @param list<array<int, array<string, mixed>>> $batches fetchAll() results, in order
     */
    private function makeConnection(array $batches): AdapterInterface&\PHPUnit\Framework\MockObject\MockObject
    {
        $select = $this->createStub(Select::class);
        foreach (['from', 'where', 'order', 'limit', 'forUpdate'] as $method) {
            $select->method($method)->willReturnCallback(
                function (...$args) use ($method, $select): Select {
                    if (count($this->selectCalls) < 6) {
                        $kept = match ($method) {
                            'from', 'where' => 2,
                            default => 1,
                        };
                        $this->selectCalls[] = [$method, array_slice($args, 0, $kept)];
                    }

                    return $select;
                }
            );
        }

        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->method('fetchAll')->willReturnOnConsecutiveCalls(...$batches);

        return $connection;
    }

    private function makeCron(
        AdapterInterface $connection,
        LoggerInterface $logger,
        ?RunTimeBudget $budget = null
    ): PruneCampaignOutcomeLog {
        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnArgument(0);

        $config = $this->createStub(Config::class);
        $config->method('getCampaignOutcomeRetentionDays')->willReturn(365);

        if ($budget === null) {
            $budget = $this->createStub(RunTimeBudget::class);
            $budget->method('isPast')->willReturn(false);
        }

        return new PruneCampaignOutcomeLog($resourceConnection, $config, $budget, $this->makeCronRunLogger($logger));
    }
}
