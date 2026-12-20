<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\Cron;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Ordo\Automation\Model\Cron\BatchedRowDeleter;
use Ordo\Automation\Model\Cron\RunTimeBudget;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

#[AllowMockObjectsWithoutExpectations]
class BatchedRowDeleterTest extends TestCase
{
    private AdapterInterface&MockObject $connection;

    private Select&MockObject $select;

    private RunTimeBudget&MockObject $budget;

    private LoggerInterface&MockObject $logger;

    /** @var list<array{0: string, 1: array<string, mixed>}> */
    private array $deletes = [];

    protected function setUp(): void
    {
        $this->select = $this->createMock(Select::class);
        $this->connection = $this->createMock(AdapterInterface::class);
        $this->connection->method('select')->willReturn($this->select);
        $this->connection->method('delete')->willReturnCallback(function (string $table, array $where): int {
            $this->deletes[] = [$table, $where];
            $ids = $where['entity_id IN (?)'] ?? $where['claim_id IN (?)'];
            self::assertIsArray($ids);

            return count($ids);
        });
        $this->budget = $this->createMock(RunTimeBudget::class);
        $this->logger = $this->createMock(LoggerInterface::class);
    }

    private function deleter(): BatchedRowDeleter
    {
        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($this->connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t): string => 'pfx_' . $t);

        return new BatchedRowDeleter($resourceConnection, $this->budget, $this->logger);
    }

    /**
     * @return list<int>
     */
    private static function ids(int $from, int $count): array
    {
        return range($from, $from + $count - 1);
    }

    public function testDeadlineIsTwoMinutesFromNow(): void
    {
        $this->budget->expects(self::once())->method('deadline')->with(120)->willReturn(5000);

        self::assertSame(5000, $this->deleter()->deadline());
    }

    public function testBuildsTheIdSelectFromTheWhereAndDeletesThoseIds(): void
    {
        $this->select->expects(self::once())->method('from')->with('pfx_ordo_x', ['entity_id'])->willReturnSelf();
        $this->select->expects(self::once())->method('limit')->with(1000)->willReturnSelf();
        $whereCalls = [];
        $this->select->expects(self::exactly(2))->method('where')
            ->willReturnCallback(function (mixed ...$args) use (&$whereCalls): Select {
                $whereCalls[] = $args;

                return $this->select;
            });
        $this->connection->expects(self::once())->method('fetchCol')->with($this->select)->willReturn([3, 7]);
        $this->budget->expects(self::never())->method('isPast');

        $deleted = $this->deleter()->deleteWhere(
            'ordo_x',
            ['read_at IS NULL', 'created_at < ?' => '2026-01-01 00:00:00'],
            9999
        );

        self::assertSame(2, $deleted);
        self::assertSame([['read_at IS NULL', null, null], ['created_at < ?', '2026-01-01 00:00:00', null]], $whereCalls);
        self::assertSame([['pfx_ordo_x', ['entity_id IN (?)' => [3, 7]]]], $this->deletes);
    }

    public function testNothingMatchingDeletesNothing(): void
    {
        $this->select->method('from')->willReturnSelf();
        $this->select->method('limit')->willReturnSelf();
        $this->connection->method('fetchCol')->willReturn([]);
        $this->connection->expects(self::never())->method('delete');

        self::assertSame(0, $this->deleter()->deleteWhere('ordo_x', [], 9999));
    }

    public function testKeepsDeletingFullBatchesUntilAShortOneWithinTheBudget(): void
    {
        $this->select->method('from')->willReturnSelf();
        $this->select->method('limit')->willReturnSelf();
        $this->connection->expects(self::exactly(3))->method('fetchCol')
            ->willReturnOnConsecutiveCalls(self::ids(1, 1000), self::ids(1001, 1000), [2001]);
        $this->budget->expects(self::exactly(2))->method('isPast')->with(9999)->willReturn(false);
        $this->logger->expects(self::never())->method('warning');

        self::assertSame(2001, $this->deleter()->deleteWhere('ordo_x', [], 9999));
        self::assertCount(3, $this->deletes);
    }

    public function testAFullBatchFollowedByNothingStopsOnTheEmptyRead(): void
    {
        $this->select->method('from')->willReturnSelf();
        $this->select->method('limit')->willReturnSelf();
        $this->connection->expects(self::exactly(2))->method('fetchCol')
            ->willReturnOnConsecutiveCalls(self::ids(1, 1000), []);
        $this->budget->method('isPast')->willReturn(false);

        self::assertSame(1000, $this->deleter()->deleteWhere('ordo_x', [], 9999));
    }

    public function testStopsAtTheDeadlineAndLogsHowFarItGot(): void
    {
        $this->select->method('from')->with('pfx_ordo_claim', ['claim_id'])->willReturnSelf();
        $this->select->method('limit')->willReturnSelf();
        $this->connection->expects(self::once())->method('fetchCol')->willReturn(self::ids(1, 1000));
        $this->budget->expects(self::once())->method('isPast')->with(42)->willReturn(true);
        $this->logger->expects(self::once())->method('warning')->with(
            'Ordo_Automation: pruning ordo_claim stopped after 120 s with 1000 rows deleted; '
            . 'the rest is deleted on the next run.'
        );

        self::assertSame(1000, $this->deleter()->deleteWhere('ordo_claim', [], 42, 'claim_id'));
        self::assertSame('pfx_ordo_claim', $this->deletes[0][0]);
    }
}
