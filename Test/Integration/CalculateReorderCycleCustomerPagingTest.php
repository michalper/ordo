<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\CustomerInterfaceFactory;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\ObjectManagerInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\PaymentFactory;
use Magento\Sales\Model\OrderFactory;
use Magento\Sales\Model\ResourceModel\Order as OrderResource;
use Magento\Store\Model\StoreManagerInterface;
use Ordo\Automation\Cron\CalculateReorderCycle;
use PHPUnit\Framework\TestCase;

/**
 * Real-DB coverage for CalculateReorderCycle reading order history one page of customers at a
 * time. Five customers with multi-order histories are created back to back, so with a page size
 * of 2 at least two page boundaries fall between them; the cycles written must be exactly the
 * hand-computed ones, and exactly what one single page (the default size) writes.
 *
 * Run from the Magento root: vendor/bin/phpunit --bootstrap app/bootstrap.php
 * vendor/michalper/ordo/Test/Integration/CalculateReorderCycleCustomerPagingTest.php
 */
class CalculateReorderCycleCustomerPagingTest extends TestCase
{
    private static ObjectManagerInterface $objectManager;

    /** @var int[] */
    private array $customerIds = [];

    /** @var int[] */
    private array $orderIds = [];

    public static function setUpBeforeClass(): void
    {
        require_once BP . '/app/bootstrap.php';
        self::$objectManager = Bootstrap::create(BP, $_SERVER)->getObjectManager();
        self::$objectManager->get(\Magento\Framework\App\State::class)->setAreaCode('crontab');
        self::$objectManager->get(\Magento\Framework\Registry::class)->register('isSecureArea', true);
    }

    protected function tearDown(): void
    {
        $connection = $this->connection();
        if ($this->customerIds !== []) {
            $connection->delete($this->table('ordo_reorder_cycle'), ['customer_id IN (?)' => $this->customerIds]);
        }
        if ($this->orderIds !== []) {
            // Order items go with the order (ON DELETE CASCADE).
            $connection->delete($this->table('sales_order'), ['entity_id IN (?)' => $this->orderIds]);
        }
        foreach ($this->customerIds as $customerId) {
            self::$objectManager->get(CustomerRepositoryInterface::class)->deleteById($customerId);
        }
        $this->customerIds = [];
        $this->orderIds = [];
    }

    public function testCyclesAreTheSameWhenCustomersSpanSeveralPages(): void
    {
        // Each customer: SKU => days-ago of each order (completed unless listed under 'canceled').
        $a = $this->createCustomerWithOrders(['ORDO-IT-PAGE-X' => [90, 60, 30], 'ORDO-IT-PAGE-Y' => [100, 80, 60, 40]]);
        $b = $this->createCustomerWithOrders(['ORDO-IT-PAGE-X' => [50, 40, 30, 20, 10]]);
        $c = $this->createCustomerWithOrders(['ORDO-IT-PAGE-X' => [25]]);
        $d = $this->createCustomerWithOrders(['ORDO-IT-PAGE-Z' => [105, 70, 35]]);
        $e = $this->createCustomerWithOrders(['ORDO-IT-PAGE-X' => [60, 45, 30]], ['ORDO-IT-PAGE-X' => [52]]);

        $expected = [
            $this->expectedRow($a, 'ORDO-IT-PAGE-X', 30, 30, 3),
            $this->expectedRow($a, 'ORDO-IT-PAGE-Y', 20, 40, 4),
            $this->expectedRow($b, 'ORDO-IT-PAGE-X', 10, 10, 5),
            // $c has a single order - no cycle.
            $this->expectedRow($d, 'ORDO-IT-PAGE-Z', 35, 35, 3),
            // The canceled order 52 days ago is ignored: 15-day cycle from the three completed ones.
            $this->expectedRow($e, 'ORDO-IT-PAGE-X', 15, 30, 3),
        ];

        self::$objectManager->create(CalculateReorderCycle::class, ['customerPageSize' => 2])->execute();
        $paged = $this->readCycles();
        self::assertSame($expected, $paged);

        $this->connection()->delete($this->table('ordo_reorder_cycle'), ['customer_id IN (?)' => $this->customerIds]);
        self::$objectManager->create(CalculateReorderCycle::class)->execute();
        self::assertSame($paged, $this->readCycles());
        self::assertNotContains($c, array_column($paged, 'customer_id'));
    }

    /**
     * @param array<string, int[]> $completed
     * @param array<string, int[]> $canceled
     */
    private function createCustomerWithOrders(array $completed, array $canceled = []): int
    {
        $customer = self::$objectManager->get(CustomerInterfaceFactory::class)->create();
        $customer->setEmail('ordo-reorder-paging-test-' . uniqid('', true) . '@example.test');
        $customer->setFirstname('Reorder');
        $customer->setLastname('Paging');
        $customer->setWebsiteId((int) self::$objectManager->get(StoreManagerInterface::class)->getWebsite()->getId());
        $customerId = (int) self::$objectManager->get(CustomerRepositoryInterface::class)->save($customer)->getId();
        $this->customerIds[] = $customerId;

        foreach ([Order::STATE_COMPLETE => $completed, Order::STATE_CANCELED => $canceled] as $state => $skus) {
            foreach ($skus as $sku => $daysAgoList) {
                foreach ($daysAgoList as $daysAgo) {
                    $this->createOrder($customerId, $state, $sku, $daysAgo);
                }
            }
        }

        return $customerId;
    }

    private function createOrder(int $customerId, string $state, string $sku, int $daysAgo): void
    {
        /** @var Order $order */
        $order = self::$objectManager->get(OrderFactory::class)->create();
        $order->setCustomerId($customerId);
        $order->setState($state);
        $order->setStatus($state);
        $order->setStoreId(1);
        $order->setGrandTotal(10.0);
        $order->setBaseGrandTotal(10.0);
        $order->setOrderCurrencyCode('USD');
        $order->setBaseCurrencyCode('USD');

        /** @var \Magento\Sales\Model\Order\Payment $payment */
        $payment = self::$objectManager->get(PaymentFactory::class)->create();
        $payment->setMethod('checkmo');
        $order->setPayment($payment);

        self::$objectManager->get(OrderResource::class)->save($order);
        $orderId = (int) $order->getId();
        $this->orderIds[] = $orderId;

        $createdAt = $this->dateDaysAgo($daysAgo) . ' 10:00:00';
        $connection = $this->connection();
        $connection->update($this->table('sales_order'), ['created_at' => $createdAt], ['entity_id = ?' => $orderId]);
        $connection->insert($this->table('sales_order_item'), [
            'order_id' => $orderId,
            'sku' => $sku,
            'product_type' => 'simple',
            'created_at' => $createdAt,
        ]);
    }

    /**
     * @return array<string, int|string>
     */
    private function expectedRow(int $customerId, string $sku, int $interval, int $lastDaysAgo, int $orders): array
    {
        return [
            'customer_id' => $customerId,
            'sku' => $sku,
            'avg_interval_days' => $interval,
            'last_order_date' => $this->dateDaysAgo($lastDaysAgo),
            'next_expected_date' => $this->dateDaysAgo($lastDaysAgo - $interval),
            'orders_considered' => $orders,
        ];
    }

    private function dateDaysAgo(int $days): string
    {
        return date('Y-m-d', (int) strtotime(date('Y-m-d') . ' ' . (-$days) . ' days'));
    }

    /**
     * @return array<int, array<string, int|string>>
     */
    private function readCycles(): array
    {
        $rows = $this->connection()->fetchAll(
            $this->connection()->select()
                ->from($this->table('ordo_reorder_cycle'), [
                    'customer_id', 'sku', 'avg_interval_days', 'last_order_date', 'next_expected_date',
                    'orders_considered',
                ])
                ->where('customer_id IN (?)', $this->customerIds)
                ->order(['customer_id ASC', 'sku ASC'])
        );

        return array_map(static fn (array $row): array => [
            'customer_id' => (int) $row['customer_id'],
            'sku' => (string) $row['sku'],
            'avg_interval_days' => (int) $row['avg_interval_days'],
            'last_order_date' => (string) $row['last_order_date'],
            'next_expected_date' => (string) $row['next_expected_date'],
            'orders_considered' => (int) $row['orders_considered'],
        ], $rows);
    }

    private function connection(): AdapterInterface
    {
        return self::$objectManager->get(ResourceConnection::class)->getConnection();
    }

    private function table(string $name): string
    {
        return self::$objectManager->get(ResourceConnection::class)->getTableName($name);
    }
}
