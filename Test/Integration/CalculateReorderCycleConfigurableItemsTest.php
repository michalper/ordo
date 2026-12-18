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
use Ordo\Automation\Cron\CalculateReorderCycle;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;

/**
 * Real-DB coverage for CalculateReorderCycle's one-row-per-order-and-SKU read. Magento stores a
 * configurable product's order line as a parent and a child sales_order_item with the same SKU;
 * reading both made every interval median 0, so a configurable product never got a cycle.
 *
 * Orders are created directly via Order model + OrderResource and their items inserted as raw
 * rows (same shortcut CohortRetentionGridCollectionTest takes) - the cron only reads
 * customer_id/state/created_at and the items' SKU.
 *
 * Run from the Magento root: vendor/bin/phpunit --bootstrap app/bootstrap.php
 * vendor/michalper/ordo/Test/Integration/CalculateReorderCycleConfigurableItemsTest.php
 */
class CalculateReorderCycleConfigurableItemsTest extends TestCase
{
    private const string SKU = 'ORDO-IT-CONFIGURABLE-CHILD';

    private static ObjectManagerInterface $objectManager;

    private int $customerId = 0;

    /** @var int[] */
    private array $orderIds = [];

    public static function setUpBeforeClass(): void
    {
        require_once BP . '/app/bootstrap.php';
        self::$objectManager = Bootstrap::create(BP, $_SERVER)->getObjectManager();
        self::$objectManager->get(\Magento\Framework\App\State::class)->setAreaCode('crontab');
        self::$objectManager->get(\Magento\Framework\Registry::class)->register('isSecureArea', true);
    }

    protected function setUp(): void
    {
        $customer = self::$objectManager->get(CustomerInterfaceFactory::class)->create();
        $customer->setEmail('ordo-reorder-cycle-test-' . uniqid('', true) . '@example.test');
        $customer->setFirstname('Reorder');
        $customer->setLastname('Test');
        $customer->setWebsiteId((int) self::$objectManager->get(StoreManagerInterface::class)->getWebsite()->getId());
        $this->customerId = (int) self::$objectManager->get(CustomerRepositoryInterface::class)->save($customer)->getId();
    }

    protected function tearDown(): void
    {
        $connection = $this->connection();
        $connection->delete($this->table('ordo_reorder_cycle'), ['customer_id = ?' => $this->customerId]);
        if ($this->orderIds !== []) {
            // Order items go with the order (ON DELETE CASCADE).
            $connection->delete($this->table('sales_order'), ['entity_id IN (?)' => $this->orderIds]);
        }
        $this->orderIds = [];
        self::$objectManager->get(CustomerRepositoryInterface::class)->deleteById($this->customerId);
    }

    public function testConfigurableProductBoughtEveryThirtyDaysGetsAThirtyDayCycle(): void
    {
        foreach ([90, 60, 30] as $daysAgo) {
            $this->createConfigurableOrder($daysAgo);
        }

        self::$objectManager->get(CalculateReorderCycle::class)->execute();

        $cycle = $this->connection()->fetchRow(
            $this->connection()->select()
                ->from($this->table('ordo_reorder_cycle'), ['avg_interval_days', 'orders_considered'])
                ->where('customer_id = ?', $this->customerId)
                ->where('sku = ?', self::SKU)
        );

        self::assertIsArray($cycle, 'Expected a reorder cycle for the configurable product.');
        self::assertSame(30, (int) $cycle['avg_interval_days']);
        self::assertSame(3, (int) $cycle['orders_considered']);
    }

    private function createConfigurableOrder(int $daysAgo): void
    {
        /** @var Order $order */
        $order = self::$objectManager->get(OrderFactory::class)->create();
        $order->setCustomerId($this->customerId);
        $order->setState(Order::STATE_COMPLETE);
        $order->setStatus('complete');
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

        $createdAt = date('Y-m-d H:i:s', (int) strtotime("-{$daysAgo} days"));
        $connection = $this->connection();
        $connection->update($this->table('sales_order'), ['created_at' => $createdAt], ['entity_id = ?' => $orderId]);

        $itemTable = $this->table('sales_order_item');
        $connection->insert($itemTable, [
            'order_id' => $orderId,
            'sku' => self::SKU,
            'product_type' => 'configurable',
            'created_at' => $createdAt,
        ]);
        $connection->insert($itemTable, [
            'order_id' => $orderId,
            'parent_item_id' => (int) $connection->lastInsertId(),
            'sku' => self::SKU,
            'product_type' => 'simple',
            'created_at' => $createdAt,
        ]);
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
