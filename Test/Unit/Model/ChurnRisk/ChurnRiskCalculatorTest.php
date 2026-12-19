<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\ChurnRisk;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Ordo\Automation\Model\ChurnRisk\ChurnRiskCalculator;
use PHPUnit\Framework\TestCase;

class ChurnRiskCalculatorTest extends TestCase
{
    private function makeSelect(): Select
    {
        $select = $this->createStub(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('where')->willReturnSelf();
        $select->method('order')->willReturnSelf();
        $select->method('distinct')->willReturnSelf();
        $select->method('limit')->willReturnSelf();

        return $select;
    }

    private function makeCalculator(AdapterInterface $connection, int $now = 1700000000): ChurnRiskCalculator
    {
        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $dateTime = $this->createStub(DateTime::class);
        $dateTime->method('gmtTimestamp')->willReturn($now);

        return new ChurnRiskCalculator($resourceConnection, $dateTime);
    }

    public function testGetChurnRiskRatioForCustomerComputesElapsedOverMedianInterval(): void
    {
        $now = 1700000000;
        // Two prior orders 10 days apart, the most recent one 15 days ago -> 15 / 10 = 1.5.
        $thirtyFiveDaysAgo = date('Y-m-d', $now - 35 * 86400);
        $twentyFiveDaysAgo = date('Y-m-d', $now - 25 * 86400);
        $fifteenDaysAgo = date('Y-m-d', $now - 15 * 86400);

        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->method('fetchCol')->willReturn([$thirtyFiveDaysAgo, $twentyFiveDaysAgo, $fifteenDaysAgo]);

        $calculator = $this->makeCalculator($connection, $now);

        self::assertEqualsWithDelta(1.5, $calculator->getChurnRiskRatioForCustomer(42), 0.1);
    }

    public function testGetChurnRiskRatioForCustomerReturnsNullWithFewerThanTwoOrders(): void
    {
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->method('fetchCol')->willReturn(['2026-01-01']);

        $calculator = $this->makeCalculator($connection);

        self::assertNull($calculator->getChurnRiskRatioForCustomer(42));
    }

    public function testGetChurnRiskRatioForCustomerReturnsNullWithNoOrders(): void
    {
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->method('fetchCol')->willReturn([]);

        $calculator = $this->makeCalculator($connection);

        self::assertNull($calculator->getChurnRiskRatioForCustomer(42));
    }

    public function testGetChurnRiskRatioForCustomerReturnsNullWhenMedianIntervalIsSameDay(): void
    {
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->method('fetchCol')->willReturn(['2026-01-01 10:00:00', '2026-01-01 11:00:00']);

        $calculator = $this->makeCalculator($connection);

        self::assertNull($calculator->getChurnRiskRatioForCustomer(42));
    }

    /**
     * A connection whose every select() records its builder calls into $calls[n], so a test can
     * pin each query's exact cursor/filter values.
     *
     * @param array<int, array<int, array{0: string, 1: array<int, mixed>}>> $calls
     * @param array<int, array<int, int|string>> $customerPages fetchCol() results, in call order
     * @param array<int, array<int, array{customer_id: int|string, created_at: string}>> $rowPages
     *     fetchAll() results, in call order
     */
    private function makeRecordingConnection(array &$calls, array $customerPages, array $rowPages): AdapterInterface
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturnCallback(function () use (&$calls): Select {
            $index = count($calls);
            $calls[$index] = [];
            $select = $this->createStub(Select::class);
            foreach (['distinct', 'from', 'where', 'order', 'limit'] as $method) {
                $select->method($method)->willReturnCallback(
                    function (mixed ...$args) use (&$calls, $index, $method, &$select): Select {
                        // PHPUnit passes the defaulted trailing arguments too - drop them.
                        while ($args !== [] && end($args) === null) {
                            array_pop($args);
                        }
                        $calls[$index][] = [$method, $args];

                        return $select;
                    }
                );
            }

            return $select;
        });
        $connection->expects(self::exactly(count($customerPages)))->method('fetchCol')
            ->willReturnOnConsecutiveCalls(...$customerPages);
        $connection->expects(self::exactly(count($rowPages)))->method('fetchAll')
            ->willReturnOnConsecutiveCalls(...$rowPages);

        return $connection;
    }

    /**
     * @return array<int, array{0: string, 1: array<int, mixed>}>
     */
    private function customerPageQuery(int $afterCustomerId, int $pageSize): array
    {
        return [
            ['distinct', [true]],
            ['from', ['sales_order', ['customer_id']]],
            ['where', ['customer_id > ?', $afterCustomerId]],
            ['where', ['state != ?', 'canceled']],
            ['order', ['customer_id ASC']],
            ['limit', [$pageSize]],
        ];
    }

    /**
     * @return array<int, array{0: string, 1: array<int, mixed>}>
     */
    private function orderDatesQuery(int $afterCustomerId, int $upToCustomerId): array
    {
        return [
            ['from', ['sales_order', ['customer_id', 'created_at']]],
            ['where', ['customer_id > ?', $afterCustomerId]],
            ['where', ['customer_id <= ?', $upToCustomerId]],
            ['where', ['state != ?', 'canceled']],
            ['order', [['customer_id ASC', 'created_at ASC']]],
        ];
    }

    private function makePagedCalculator(AdapterInterface $connection, int $pageSize, int $now): ChurnRiskCalculator
    {
        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $dateTime = $this->createStub(DateTime::class);
        $dateTime->method('gmtTimestamp')->willReturn($now);

        return new ChurnRiskCalculator($resourceConnection, $dateTime, $pageSize);
    }

    public function testGetChurnRiskRatiosForAllCustomersGroupsByCustomerAcrossPages(): void
    {
        $now = 1700000000;
        $thirtyDaysAgo = date('Y-m-d H:i:s', $now - 30 * 86400);
        $twentyDaysAgo = date('Y-m-d H:i:s', $now - 20 * 86400);
        $tenDaysAgo = date('Y-m-d H:i:s', $now - 10 * 86400);

        $calls = [];
        $connection = $this->makeRecordingConnection(
            $calls,
            // Page size 2: a full first page (customers 1 and 2), then a short last page (3).
            // Ids come back from the database as strings.
            [['1', '2'], ['3']],
            [
                [
                    // Customer 1: interval 10 days, last order 10 days ago -> ratio 1.0.
                    ['customer_id' => '1', 'created_at' => $twentyDaysAgo],
                    ['customer_id' => '1', 'created_at' => $tenDaysAgo],
                    // Customer 2: only one order -> no baseline, excluded entirely.
                    ['customer_id' => '2', 'created_at' => $tenDaysAgo],
                ],
                [
                    // Customer 3: interval 10 days, last order 20 days ago -> ratio 2.0.
                    ['customer_id' => '3', 'created_at' => $thirtyDaysAgo],
                    ['customer_id' => '3', 'created_at' => $twentyDaysAgo],
                ],
            ]
        );

        $ratios = $this->makePagedCalculator($connection, 2, $now)->getChurnRiskRatiosForAllCustomers();

        self::assertSame([1, 3], array_keys($ratios));
        self::assertEqualsWithDelta(1.0, $ratios[1], 0.0001);
        self::assertEqualsWithDelta(2.0, $ratios[3], 0.0001);
        self::assertSame([
            $this->customerPageQuery(0, 2),
            $this->orderDatesQuery(0, 2),
            $this->customerPageQuery(2, 2),
            $this->orderDatesQuery(2, 3),
        ], $calls);
    }

    public function testGetChurnRiskRatiosForAllCustomersStopsOnAnEmptyPageAfterAFullOne(): void
    {
        $now = 1700000000;
        $calls = [];
        $connection = $this->makeRecordingConnection(
            $calls,
            [['7'], []],
            [[
                ['customer_id' => '7', 'created_at' => date('Y-m-d H:i:s', $now - 20 * 86400)],
                ['customer_id' => '7', 'created_at' => date('Y-m-d H:i:s', $now - 10 * 86400)],
            ]]
        );

        $ratios = $this->makePagedCalculator($connection, 1, $now)->getChurnRiskRatiosForAllCustomers();

        self::assertSame([7], array_keys($ratios));
        self::assertSame([
            $this->customerPageQuery(0, 1),
            $this->orderDatesQuery(0, 7),
            $this->customerPageQuery(7, 1),
        ], $calls);
    }

    public function testGetChurnRiskRatiosForAllCustomersReadsAThousandCustomersPerPageByDefault(): void
    {
        $calls = [];
        $connection = $this->makeRecordingConnection($calls, [[]], []);

        self::assertSame([], $this->makeCalculator($connection)->getChurnRiskRatiosForAllCustomers());
        self::assertSame([$this->customerPageQuery(0, 1000)], $calls);
    }

    /**
     * The snapshot cache Segment\SegmentMemberResolver relies on - see RfmCalculatorTest's
     * identical coverage of its own aggregates/all-customer-ids snapshot for the full reasoning.
     */
    public function testGetChurnRiskRatiosForAllCustomersCachesUntilResetSnapshotCache(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->expects(self::exactly(2))->method('fetchCol')->willReturn([]);

        $calculator = $this->makeCalculator($connection);

        $calculator->getChurnRiskRatiosForAllCustomers();
        $calculator->getChurnRiskRatiosForAllCustomers();
        $calculator->resetSnapshotCache();
        $calculator->getChurnRiskRatiosForAllCustomers();
    }
}
