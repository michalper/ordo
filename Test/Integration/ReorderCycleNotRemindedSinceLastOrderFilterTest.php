<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\ObjectManagerInterface;
use Ordo\Automation\Model\ResourceModel\ReorderCycle\CollectionFactory;
use PHPUnit\Framework\TestCase;

/**
 * Real-DB coverage for ReorderCycle\Collection::addNotRemindedSinceLastOrderFilter() - a
 * NOT EXISTS subquery against ordo_reorder_reminder_log that a mocked adapter can't verify.
 * Without it SendReorderReminders re-sent the same reminder every day to a customer who stopped
 * buying, because next_expected_date only moves when a new order comes in.
 *
 * Run from the Magento root: vendor/bin/phpunit --bootstrap app/bootstrap.php
 * vendor/michalper/ordo/Test/Integration/ReorderCycleNotRemindedSinceLastOrderFilterTest.php
 */
class ReorderCycleNotRemindedSinceLastOrderFilterTest extends TestCase
{
    private const int CUSTOMER_ID = 987654321;

    private static ObjectManagerInterface $objectManager;

    public static function setUpBeforeClass(): void
    {
        require_once BP . '/app/bootstrap.php';
        $bootstrap = Bootstrap::create(BP, $_SERVER);
        self::$objectManager = $bootstrap->getObjectManager();
    }

    protected function tearDown(): void
    {
        $resource = self::$objectManager->get(ResourceConnection::class);
        // The reminder log rows go with the cycle (ON DELETE CASCADE).
        $resource->getConnection()->delete(
            $resource->getTableName('ordo_reorder_cycle'),
            ['customer_id = ?' => self::CUSTOMER_ID]
        );
    }

    public function testCycleRemindedAfterLastOrderIsNotDueAgain(): void
    {
        $cycleId = $this->createCycle('ORDO-IT-REMINDED', '-35 days');
        $this->logReminder($cycleId, '-1 day');

        self::assertNotContains($cycleId, $this->dueCycleIds());
    }

    public function testCycleNeverRemindedIsDue(): void
    {
        $cycleId = $this->createCycle('ORDO-IT-NEVER', '-35 days');

        self::assertContains($cycleId, $this->dueCycleIds());
    }

    public function testReminderFromBeforeTheLastOrderDoesNotBlockTheNewCycle(): void
    {
        $cycleId = $this->createCycle('ORDO-IT-REORDERED', '-30 days');
        $this->logReminder($cycleId, '-40 days');

        self::assertContains($cycleId, $this->dueCycleIds());
    }

    public function testReminderSentOnTheDayOfTheLastOrderBelongsToThePreviousCycle(): void
    {
        $cycleId = $this->createCycle('ORDO-IT-SAMEDAY', '-30 days');
        $this->logReminder($cycleId, '-30 days', '07:00:00');

        self::assertContains($cycleId, $this->dueCycleIds());
    }

    public function testACycleExpectedLongAgoIsLeftOut(): void
    {
        $recent = $this->createCycle('ORDO-IT-RECENT', '-60 days', '-30 days');
        $old = $this->createCycle('ORDO-IT-OLD', '-61 days', '-31 days');

        self::assertSame([$recent], $this->dueCycleIds(date('Y-m-d', (int) strtotime('-30 days'))));
        self::assertEqualsCanonicalizing([$recent, $old], $this->dueCycleIds());
    }

    /**
     * @return int[]
     */
    private function dueCycleIds(?string $oldest = null): array
    {
        $collection = self::$objectManager->get(CollectionFactory::class)->create();
        $collection->addDueTodayFilter(date('Y-m-d'));
        if ($oldest !== null) {
            $collection->addExpectedSinceFilter($oldest);
        }
        $collection->addNotRemindedSinceLastOrderFilter();
        $collection->addFieldToFilter('customer_id', self::CUSTOMER_ID);

        return array_map('intval', $collection->getAllIds());
    }

    private function createCycle(string $sku, string $lastOrderOffset, string $expectedOffset = '-1 day'): int
    {
        $resource = self::$objectManager->get(ResourceConnection::class);
        $connection = $resource->getConnection();
        $connection->insert($resource->getTableName('ordo_reorder_cycle'), [
            'customer_id' => self::CUSTOMER_ID,
            'sku' => $sku,
            'avg_interval_days' => 30,
            'last_order_date' => date('Y-m-d', (int) strtotime($lastOrderOffset)),
            'next_expected_date' => date('Y-m-d', (int) strtotime($expectedOffset)),
            'orders_considered' => 3,
        ]);

        return (int) $connection->lastInsertId();
    }

    private function logReminder(int $cycleId, string $dayOffset, ?string $time = null): void
    {
        $sentAt = $time === null
            ? date('Y-m-d H:i:s', (int) strtotime($dayOffset))
            : date('Y-m-d', (int) strtotime($dayOffset)) . ' ' . $time;

        $resource = self::$objectManager->get(ResourceConnection::class);
        $resource->getConnection()->insert($resource->getTableName('ordo_reorder_reminder_log'), [
            'reorder_cycle_id' => $cycleId,
            'sent_at' => $sentAt,
        ]);
    }
}
