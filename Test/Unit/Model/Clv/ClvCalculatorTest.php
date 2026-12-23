<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\Clv;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\Clv\ClvCalculator;
use PHPUnit\Framework\TestCase;

class ClvCalculatorTest extends TestCase
{
    /**
     * @param list<array<string, string>> $rows
     */
    private function statementOf(array $rows): \Zend_Db_Statement_Interface
    {
        $statement = $this->createStub(\Zend_Db_Statement_Interface::class);
        $statement->method('fetch')->willReturnOnConsecutiveCalls(...[...$rows, false]);

        return $statement;
    }

    private function makeSelect(): Select
    {
        $select = $this->createStub(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('where')->willReturnSelf();
        $select->method('join')->willReturnSelf();
        $select->method('group')->willReturnSelf();
        $select->method('order')->willReturnSelf();
        $select->method('limit')->willReturnSelf();

        return $select;
    }

    private function makeCalculator(
        AdapterInterface $connection,
        int $now = 1700000000,
        int $projectionYears = 3,
        int $minTenureMonths = 1
    ): ClvCalculator {
        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $dateTime = $this->createStub(DateTime::class);
        $dateTime->method('gmtTimestamp')->willReturn($now);

        $config = $this->createStub(Config::class);
        $config->method('getClvProjectionYears')->willReturn($projectionYears);
        $config->method('getClvMinTenureMonths')->willReturn($minTenureMonths);

        return new ClvCalculator($resourceConnection, $dateTime, $config);
    }

    public function testGetProjectedClvMultipliesAovByAnnualizedFrequencyByProjectionWindow(): void
    {
        $now = 1700000000;
        $oneYearAgo = date('Y-m-d H:i:s', $now - 365 * 86400);

        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->method('fetchRow')->willReturn([
            'frequency' => '4',
            'monetary' => '400.00',
            'first_order_at' => $oneYearAgo,
        ]);

        $calculator = $this->makeCalculator($connection, $now, 3);

        // AOV 100 x 4 orders/year x 3-year projection = 1200.
        self::assertEqualsWithDelta(1200.0, $calculator->getProjectedClv(42), 1.0);
    }

    public function testGetProjectedClvReadsSpendLessRefunds(): void
    {
        $select = $this->createMock(Select::class);
        $select->expects(self::once())->method('from')->with('sales_order', [
            'frequency' => 'COUNT(*)',
            'monetary' => 'SUM(base_grand_total - COALESCE(base_total_refunded, 0))',
            'first_order_at' => 'MIN(created_at)',
        ])->willReturnSelf();
        $select->method('where')->willReturnSelf();
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->method('fetchRow')->willReturn(false);

        self::assertSame(0.0, $this->makeCalculator($connection)->getProjectedClv(42));
    }

    public function testGetProjectedClvReturnsZeroWithNoOrders(): void
    {
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->method('fetchRow')->willReturn(['frequency' => '0', 'monetary' => null, 'first_order_at' => null]);

        $calculator = $this->makeCalculator($connection);

        self::assertSame(0.0, $calculator->getProjectedClv(42));
    }

    public function testComputeClvForAllCustomersScoresEachCustomer(): void
    {
        $now = 1700000000;
        $oneYearAgo = date('Y-m-d H:i:s', $now - 365 * 86400);

        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->method('query')->willReturn($this->statementOf([
            [
                'customer_id' => '42',
                'frequency' => '4',
                'monetary' => '400.00',
                'first_order_at' => $oneYearAgo,
            ],
        ]));

        $calculator = $this->makeCalculator($connection, $now, 3);
        $scores = $calculator->computeClvForAllCustomers();

        self::assertEqualsWithDelta(1200.0, $scores[42], 1.0);
    }

    public function testComputeClvForAllCustomersReadsOneGroupedQueryWithoutPaging(): void
    {
        $select = $this->createMock(Select::class);
        $select->expects(self::once())->method('from')->with(
            'sales_order',
            ['customer_id' => 'customer_id', 'frequency' => 'COUNT(*)', 'monetary' => 'SUM(base_grand_total - COALESCE(base_total_refunded, 0))', 'first_order_at' => 'MIN(created_at)']
        )->willReturnSelf();
        $whereCalls = [];
        $select->method('where')->willReturnCallback(function (mixed ...$args) use (&$whereCalls, $select): Select {
            $whereCalls[] = array_slice($args, 0, 2);

            return $select;
        });
        $select->expects(self::once())->method('group')->with('customer_id')->willReturnSelf();
        $select->expects(self::never())->method('limit');
        $select->expects(self::never())->method('limitPage');

        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->expects(self::once())->method('query')->with($select)->willReturn($this->statementOf([
            // Zero-padded on purpose: the id must come back as the int 7, not the string key '07'.
            ['customer_id' => '07', 'frequency' => '1', 'monetary' => '10.00', 'first_order_at' => '2023-01-01 00:00:00'],
            ['customer_id' => '9', 'frequency' => '2', 'monetary' => '20.00', 'first_order_at' => '2023-01-01 00:00:00'],
        ]));
        $connection->expects(self::never())->method('fetchAll');

        self::assertSame([7, 9], array_keys($this->makeCalculator($connection)->computeClvForAllCustomers()));
        self::assertSame([['state != ?', 'canceled'], ['customer_id IS NOT NULL', null]], $whereCalls);
    }

    /**
     * The tenure floor (getClvMinTenureMonths) keeps a brand-new customer's first order from
     * annualizing into a near-infinite run rate — a 1-day-old customer with one 100.00 order
     * and a 6-month floor projects as 100 x (1 / 0.5y) x 3y = 600, not thousands.
     */
    public function testProjectionFloorsTenureAtTheConfiguredMinimum(): void
    {
        $now = 1700000000;
        $yesterday = date('Y-m-d H:i:s', $now - 86400);

        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->method('fetchRow')->willReturn([
            'frequency' => '1',
            'monetary' => '100.00',
            'first_order_at' => $yesterday,
        ]);

        $calculator = $this->makeCalculator($connection, $now, 3, 6);

        self::assertEqualsWithDelta(600.0, $calculator->getProjectedClv(42), 0.5);
    }

    public function testGetClvScoresReturnsCachedValueWithinTtl(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->expects(self::once())->method('fetchAll')->willReturn([
            ['customer_id' => '42', 'clv_score' => '1234.5000'],
        ]);

        $calculator = $this->makeCalculator($connection);

        self::assertSame([42 => 1234.5], $calculator->getClvScores());
        // Second call within the cache TTL must not query the DB again.
        self::assertSame([42 => 1234.5], $calculator->getClvScores());
    }

    public function testGetClvScoresFallsBackToLiveComputeWhenStoredTableEmpty(): void
    {
        $now = 1700000000;
        $oneYearAgo = date('Y-m-d H:i:s', $now - 365 * 86400);

        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->method('fetchAll')->willReturn([]);
        $connection->method('query')->willReturn($this->statementOf([
            [
                'customer_id' => '42',
                'frequency' => '4',
                'monetary' => '400.00',
                'first_order_at' => $oneYearAgo,
            ],
        ]));

        $calculator = $this->makeCalculator($connection, $now, 3);
        $scores = $calculator->getClvScores();

        self::assertEqualsWithDelta(1200.0, $scores[42], 1.0);
    }

    public function testGetClvScoresReadsStoredScoresWhenPopulated(): void
    {
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->method('fetchAll')->willReturn([
            ['customer_id' => '42', 'clv_score' => '1234.5000'],
        ]);

        $calculator = $this->makeCalculator($connection);

        self::assertSame([42 => 1234.5], $calculator->getClvScores());
    }

    public function testRecomputeAndStoreScoresDeletesThenInsertsRows(): void
    {
        $now = 1700000000;
        $oneYearAgo = date('Y-m-d H:i:s', $now - 365 * 86400);

        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->method('query')->willReturn($this->statementOf([
            [
                'customer_id' => '42',
                'frequency' => '4',
                'monetary' => '400.00',
                'first_order_at' => $oneYearAgo,
            ],
        ]));
        $connection->expects(self::once())->method('delete')->with('ordo_customer_clv_score');
        $connection->expects(self::once())->method('insertMultiple')->with(
            'ordo_customer_clv_score',
            self::callback(function (array $rows): bool {
                self::assertCount(1, $rows);
                self::assertSame(42, $rows[0]['customer_id']);
                self::assertEqualsWithDelta(1200.0, $rows[0]['clv_score'], 1.0);

                return true;
            })
        );

        $calls = [];
        foreach (['beginTransaction', 'delete', 'insertMultiple', 'commit'] as $method) {
            $connection->method($method)->willReturnCallback(function () use (&$calls, $method, $connection) {
                $calls[] = $method;
                return $method === 'beginTransaction' || $method === 'commit' ? $connection : 1;
            });
        }
        $connection->expects(self::never())->method('rollBack');

        $calculator = $this->makeCalculator($connection, $now, 3);
        $calculator->recomputeAndStoreScores();

        self::assertSame(['beginTransaction', 'delete', 'insertMultiple', 'commit'], $calls);
    }

    public function testRecomputeAndStoreScoresRollsBackAndRethrowsWhenAnInsertFails(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->method('query')->willReturn($this->statementOf([
            ['customer_id' => '42', 'frequency' => '4', 'monetary' => '400.00', 'first_order_at' => '2023-01-01 00:00:00'],
        ]));
        $connection->expects(self::once())->method('beginTransaction');
        $connection->expects(self::once())->method('delete')->with('ordo_customer_clv_score');
        $failure = new \RuntimeException('insert failed');
        $connection->method('insertMultiple')->willThrowException($failure);
        $connection->expects(self::never())->method('commit');
        $connection->expects(self::once())->method('rollBack');

        try {
            $this->makeCalculator($connection)->recomputeAndStoreScores();
            self::fail('The insert failure should be rethrown.');
        } catch (\RuntimeException $e) {
            self::assertSame($failure, $e);
        }
    }

    public function testRecomputeAndStoreScoresSkipsInsertWhenNoCustomers(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->method('query')->willReturn($this->statementOf([]));
        $connection->expects(self::once())->method('beginTransaction');
        $connection->expects(self::once())->method('delete')->with('ordo_customer_clv_score');
        $connection->expects(self::never())->method('insertMultiple');
        $connection->expects(self::once())->method('commit');

        $calculator = $this->makeCalculator($connection);
        $calculator->recomputeAndStoreScores();
    }

    public function testResetScoresForCustomersDeletesMatchingRows(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects(self::once())
            ->method('delete')
            ->with('ordo_customer_clv_score', ['customer_id IN (?)' => [42, 43]])
            ->willReturn(2);

        $calculator = $this->makeCalculator($connection);

        self::assertSame(2, $calculator->resetScoresForCustomers([42, 43]));
    }

    public function testResetScoresForCustomersReturnsZeroForEmptyList(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects(self::never())->method('delete');

        $calculator = $this->makeCalculator($connection);

        self::assertSame(0, $calculator->resetScoresForCustomers([]));
    }

    /**
     * The database sums and counts the stored scores of customers that still exist - one query,
     * never every score row pulled into PHP (fetchAll).
     */
    public function testGetAverageClvScoreAveragesStoredScoresInTheDatabase(): void
    {
        $select = $this->createMock(Select::class);
        $select->expects(self::once())->method('from')->with(
            self::identicalTo(['s' => 'ordo_customer_clv_score']),
            self::identicalTo(['clv_sum' => 'SUM(s.clv_score)', 'clv_count' => 'COUNT(*)'])
        )->willReturnSelf();
        $select->expects(self::once())->method('join')
            ->with(['c' => 'customer_entity'], 's.customer_id = c.entity_id', [])
            ->willReturnSelf();

        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->expects(self::once())->method('fetchRow')->with($select)
            ->willReturn(['clv_sum' => '401.0000', 'clv_count' => '2']);
        $connection->expects(self::never())->method('fetchAll');

        self::assertSame(200.5, $this->makeCalculator($connection)->getAverageClvScore());
    }

    /**
     * Empty stored table (the CLV cron has not run yet): null, and no live compute of every
     * customer's CLV inside the dashboard request.
     */
    public function testGetAverageClvScoreIsNullWhenTheTableIsEmptyAndNeverComputesLive(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->expects(self::once())->method('fetchRow')->willReturn(['clv_sum' => null, 'clv_count' => '0']);
        $connection->expects(self::never())->method('fetchAll');

        self::assertNull($this->makeCalculator($connection)->getAverageClvScore());
    }
}
