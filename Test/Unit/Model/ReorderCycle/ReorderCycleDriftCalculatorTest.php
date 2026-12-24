<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\ReorderCycle;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Ordo\Automation\Model\ReorderCycle\ReorderCycleDriftCalculator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ReorderCycleDriftCalculatorTest extends TestCase
{
    private function makeSelect(): Select
    {
        $select = $this->createStub(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('where')->willReturnSelf();
        $select->method('group')->willReturnSelf();

        return $select;
    }

    private function makeCalculator(AdapterInterface $connection, int $now = 1700000000): ReorderCycleDriftCalculator
    {
        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $dateTime = $this->createStub(DateTime::class);
        $dateTime->method('gmtTimestamp')->willReturn($now);

        return new ReorderCycleDriftCalculator($resourceConnection, $dateTime);
    }

    public function testGetDriftRatioForCustomerComputesElapsedOverAverageInterval(): void
    {
        $now = 1700000000;
        $fifteenDaysAgo = date('Y-m-d', $now - 15 * 86400);

        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->method('fetchAll')->willReturn([
            ['avg_interval_days' => 10, 'last_order_date' => $fifteenDaysAgo],
        ]);

        $calculator = $this->makeCalculator($connection, $now);

        self::assertEqualsWithDelta(1.5, $calculator->getDriftRatioForCustomer(42), 0.1);
    }

    public function testGetDriftRatioForCustomerReturnsTheWorstRatioAcrossMultipleCycles(): void
    {
        $now = 1700000000;
        $fiveDaysAgo = date('Y-m-d', $now - 5 * 86400);
        $twentyDaysAgo = date('Y-m-d', $now - 20 * 86400);

        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->method('fetchAll')->willReturn([
            // 5 / 10 = 0.5 - the better-behaved SKU
            ['avg_interval_days' => 10, 'last_order_date' => $fiveDaysAgo],
            // 20 / 10 = 2.0 - the worst, and the one that should win
            ['avg_interval_days' => 10, 'last_order_date' => $twentyDaysAgo],
        ]);

        $calculator = $this->makeCalculator($connection, $now);

        self::assertEqualsWithDelta(2.0, $calculator->getDriftRatioForCustomer(42), 0.1);
    }

    public function testGetDriftRatioForCustomerReturnsNullWhenNoCyclesExist(): void
    {
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->method('fetchAll')->willReturn([]);

        $calculator = $this->makeCalculator($connection);

        self::assertNull($calculator->getDriftRatioForCustomer(42));
    }

    public function testGetDriftRatioForCustomerSkipsAZeroIntervalRow(): void
    {
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->method('fetchAll')->willReturn([
            ['avg_interval_days' => 0, 'last_order_date' => '2026-01-01'],
        ]);

        $calculator = $this->makeCalculator($connection);

        self::assertNull($calculator->getDriftRatioForCustomer(42));
    }

    public function testGetDriftRatiosForAllCustomersLetsTheDatabasePickTheWorstRatio(): void
    {
        $calls = [];
        $select = $this->createStub(Select::class);
        foreach (['from', 'where', 'group'] as $method) {
            $select->method($method)->willReturnCallback(
                static function (mixed ...$args) use (&$calls, $select, $method): Select {
                    $calls[$method] = $args;

                    return $select;
                }
            );
        }
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->expects(self::once())->method('fetchPairs')->with($select)
            ->willReturn([1 => '2.0000', 2 => '0.5000']);

        $ratios = $this->makeCalculator($connection, 1700000000)->getDriftRatiosForAllCustomers();

        self::assertSame([1 => 2.0, 2 => 0.5], $ratios);
        self::assertSame('ordo_reorder_cycle', $calls['from'][0] ?? null);
        $columns = $calls['from'][1] ?? [];
        self::assertIsArray($columns);
        self::assertSame('customer_id', $columns[0] ?? null);
        self::assertInstanceOf(\Zend_Db_Expr::class, $columns['ratio'] ?? null);
        self::assertSame(
            'MAX(GREATEST(1700000000 - UNIX_TIMESTAMP(last_order_date), 0) / 86400 / avg_interval_days)',
            (string) $columns['ratio']
        );
        self::assertSame(['avg_interval_days >= ?', 1], array_slice($calls['where'] ?? [], 0, 2));
        self::assertSame('customer_id', $calls['group'][0] ?? null);
    }

    /**
     * The snapshot cache Segment\SegmentMemberResolver relies on - see RfmCalculatorTest's
     * identical coverage of its own aggregates/all-customer-ids snapshot for the full reasoning.
     */
    public function testGetDriftRatiosForAllCustomersCachesUntilResetSnapshotCache(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->expects(self::exactly(2))->method('fetchPairs')->willReturn([]);

        $calculator = $this->makeCalculator($connection);

        $calculator->getDriftRatiosForAllCustomers();
        $calculator->getDriftRatiosForAllCustomers();
        $calculator->resetSnapshotCache();
        $calculator->getDriftRatiosForAllCustomers();
    }

    /**
     * @param array<string, string> $ageCondition
     */
    #[DataProvider('ageLimits')]
    public function testAtRiskCustomersAreThoseWhoseOrderIsNotOverdueForTooLong(
        int $maxAgeDays,
        array $ageCondition
    ): void {
        $where = [];
        $select = $this->createStub(Select::class);
        $select->method('distinct')->willReturnSelf();
        $select->method('from')->willReturnSelf();
        $select->method('where')->willReturnCallback(
            static function (string $condition, mixed $value) use (&$where, $select): Select {
                $where[$condition] = $value;

                return $select;
            }
        );
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->method('fetchCol')->willReturn(['5', '7']);

        self::assertSame(
            [5, 7],
            $this->makeCalculator($connection, 1700000000)->getAtRiskCustomerIds(0.75, $maxAgeDays)
        );
        self::assertSame([
            'avg_interval_days >= ?' => 1,
            'GREATEST(1700000000 - UNIX_TIMESTAMP(last_order_date), 0) / 86400 / avg_interval_days >= ?' => '0.75',
        ] + $ageCondition, $where);
    }

    /**
     * @return array<string, array{int, array<string, string>}>
     */
    public static function ageLimits(): array
    {
        return [
            'limit' => [30, ['next_expected_date >= ?' => '2023-10-15']],
            'one day' => [1, ['next_expected_date >= ?' => '2023-11-13']],
            'no limit' => [0, []],
        ];
    }
}
