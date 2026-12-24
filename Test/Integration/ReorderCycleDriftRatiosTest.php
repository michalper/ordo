<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\ObjectManagerInterface;
use Ordo\Automation\Model\ReorderCycle\ReorderCycleDriftCalculator;
use PHPUnit\Framework\TestCase;

/**
 * The drift ratios computed by the database for all customers equal the ones computed in PHP for
 * a single customer. Everything runs in one transaction that is rolled back.
 *
 * Run from the Magento root: vendor/bin/phpunit --bootstrap app/bootstrap.php
 * vendor/michalper/ordo/Test/Integration/ReorderCycleDriftRatiosTest.php
 */
class ReorderCycleDriftRatiosTest extends TestCase
{
    private static ObjectManagerInterface $objectManager;

    public static function setUpBeforeClass(): void
    {
        require_once BP . '/app/bootstrap.php';
        self::$objectManager = Bootstrap::create(BP, $_SERVER)->getObjectManager();
    }

    public function testAllCustomersMatchTheSingleCustomerCalculation(): void
    {
        $resource = self::$objectManager->get(ResourceConnection::class);
        $connection = $resource->getConnection();
        $connection->beginTransaction();
        try {
            // [average interval in days, last order this many days ago]
            $late = $this->customerWithCycles($resource, [[10, 5], [10, 20]]);
            $orderedInTheFuture = $this->customerWithCycles($resource, [[10, -3]]);
            $noInterval = $this->customerWithCycles($resource, [[0, 20]]);

            $calculator = self::$objectManager->create(ReorderCycleDriftCalculator::class);
            $ratios = $calculator->getDriftRatiosForAllCustomers();

            self::assertArrayHasKey($late, $ratios);
            self::assertGreaterThanOrEqual(2.0, $ratios[$late]);
            self::assertEqualsWithDelta($calculator->getDriftRatioForCustomer($late), $ratios[$late], 0.001);
            self::assertSame(0.0, $ratios[$orderedInTheFuture] ?? null);
            self::assertArrayNotHasKey($noInterval, $ratios);
        } finally {
            $connection->rollBack();
        }
    }

    public function testACustomerWhoStoppedBuyingLongAgoIsNoLongerAtRisk(): void
    {
        $resource = self::$objectManager->get(ResourceConnection::class);
        $connection = $resource->getConnection();
        $connection->beginTransaction();
        try {
            $onSchedule = $this->customerWithCycles($resource, [[10, 2]]);
            $late = $this->customerWithCycles($resource, [[10, 20]]);
            $gone = $this->customerWithCycles($resource, [[10, 400]]);
            // Stopped buying one product long ago, is late with another.
            $lateWithOneOfTwo = $this->customerWithCycles($resource, [[10, 400], [10, 20]]);
            $all = [$onSchedule, $late, $gone, $lateWithOneOfTwo];

            $calculator = self::$objectManager->create(ReorderCycleDriftCalculator::class);

            self::assertEqualsCanonicalizing(
                [$late, $lateWithOneOfTwo],
                array_intersect($calculator->getAtRiskCustomerIds(0.75, 30), $all)
            );
            self::assertEqualsCanonicalizing(
                [$late, $gone, $lateWithOneOfTwo],
                array_intersect($calculator->getAtRiskCustomerIds(0.75, 0), $all)
            );
        } finally {
            $connection->rollBack();
        }
    }

    /**
     * @param list<array{0: int, 1: int}> $cycles
     */
    private function customerWithCycles(ResourceConnection $resource, array $cycles): int
    {
        $connection = $resource->getConnection();
        $connection->insert(
            $resource->getTableName('customer_entity'),
            ['email' => uniqid('drift-', true) . '@example.com']
        );
        $customerId = (int) $connection->lastInsertId();
        foreach ($cycles as $index => [$interval, $daysAgo]) {
            $connection->insert($resource->getTableName('ordo_reorder_cycle'), [
                'customer_id' => $customerId,
                'sku' => 'ordo-drift-' . $index,
                'avg_interval_days' => $interval,
                'last_order_date' => gmdate('Y-m-d', time() - $daysAgo * 86400),
                'next_expected_date' => gmdate('Y-m-d', time() + ($interval - $daysAgo) * 86400),
                'orders_considered' => 3,
            ]);
        }

        return $customerId;
    }
}
