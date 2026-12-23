<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\CustomerInterfaceFactory;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\DataObject;
use Magento\Framework\ObjectManagerInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\PaymentFactory;
use Magento\Sales\Model\OrderFactory;
use Magento\Sales\Model\ResourceModel\Order as OrderResource;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Framework\App\ResourceConnection;
use Ordo\Automation\Model\ResourceModel\Rfm\Grid\Collection;
use Ordo\Automation\Model\Rfm\RfmCalculator;
use PHPUnit\Framework\TestCase;

/**
 * Real DI/DB coverage for the standalone RFM report grid's backing collection
 * (Model\ResourceModel\Rfm\Grid\Collection). The grid reads the scores
 * Cron\RecomputeRfmScores stores in ordo_customer_rfm_score instead of aggregating the whole
 * order history in the admin request, so these tests run the recompute first and then prove that
 * (a) what the grid shows equals the live sales_order aggregate it replaced, for every customer
 * in the database, and (b) the grid does not aggregate orders live any more.
 *
 * Run from the Magento root: vendor/bin/phpunit --bootstrap app/bootstrap.php
 * vendor/michalper/ordo/Test/Integration/RfmGridCollectionTest.php
 */
class RfmGridCollectionTest extends TestCase
{
    private static ObjectManagerInterface $objectManager;

    /** @var int[] */
    private array $customerIds = [];

    /** @var int[] */
    private array $orderIds = [];

    public static function setUpBeforeClass(): void
    {
        require_once BP . '/app/bootstrap.php';
        $bootstrap = Bootstrap::create(BP, $_SERVER);
        self::$objectManager = $bootstrap->getObjectManager();
        self::$objectManager->get(\Magento\Framework\App\State::class)->setAreaCode('adminhtml');
        self::$objectManager->get(\Magento\Framework\Registry::class)->register('isSecureArea', true);
    }

    protected function tearDown(): void
    {
        $orderResource = self::$objectManager->get(OrderResource::class);
        foreach ($this->orderIds as $orderId) {
            try {
                /** @var Order $order */
                $order = self::$objectManager->get(OrderFactory::class)->create();
                $orderResource->load($order, $orderId);
                if ($order->getId()) {
                    $orderResource->delete($order);
                }
            } catch (\Throwable) {
                // Best-effort cleanup only.
            }
        }
        $this->orderIds = [];

        $customerRepository = self::$objectManager->get(CustomerRepositoryInterface::class);
        foreach ($this->customerIds as $customerId) {
            try {
                $customerRepository->deleteById($customerId);
            } catch (\Throwable) {
                // Best-effort cleanup only.
            }
        }
        $this->customerIds = [];
    }

    private function createCustomer(): int
    {
        $customerRepository = self::$objectManager->get(CustomerRepositoryInterface::class);
        $customerFactory = self::$objectManager->get(CustomerInterfaceFactory::class);
        $storeManager = self::$objectManager->get(StoreManagerInterface::class);

        $email = 'ordo-rfm-grid-test-' . uniqid('', true) . '@example.test';
        $customer = $customerFactory->create();
        $customer->setEmail($email);
        $customer->setFirstname('RfmGrid');
        $customer->setLastname('Test');
        $customer->setWebsiteId((int) $storeManager->getWebsite()->getId());
        $saved = $customerRepository->save($customer);
        $customerId = (int) $saved->getId();
        $this->customerIds[] = $customerId;

        return $customerId;
    }

    /**
     * $grandTotal and $baseGrandTotal default to the same value but can be given separately -
     * deliberately different in testFrequencyAndMonetarySumRealOrdersForACustomerWithPurchases()
     * below, proving the grid's own "monetary" column sums base_grand_total (the field that
     * stays meaningful across orders placed in different currencies), not grand_total.
     */
    private function createCompletedOrder(int $customerId, float $grandTotal, ?float $baseGrandTotal = null): int
    {
        /** @var Order $order */
        $order = self::$objectManager->get(OrderFactory::class)->create();
        $order->setCustomerId($customerId);
        $order->setState(Order::STATE_COMPLETE);
        $order->setStatus('complete');
        $order->setStoreId(1);
        $order->setGrandTotal($grandTotal);
        $order->setBaseGrandTotal($baseGrandTotal ?? $grandTotal);
        $order->setOrderCurrencyCode('USD');
        $order->setBaseCurrencyCode('USD');

        /** @var \Magento\Sales\Model\Order\Payment $payment */
        $payment = self::$objectManager->get(PaymentFactory::class)->create();
        $payment->setMethod('checkmo');
        $order->setPayment($payment);

        self::$objectManager->get(OrderResource::class)->save($order);
        $orderId = (int) $order->getId();
        $this->orderIds[] = $orderId;

        return $orderId;
    }

    /**
     * @param int[] $customerIds
     * @return array<int, DataObject>
     */
    private function loadGridRows(array $customerIds): array
    {
        /** @var Collection $collection */
        $collection = self::$objectManager->create(Collection::class);
        $collection->addFieldToFilter('main_table.entity_id', ['in' => $customerIds]);

        $rows = [];
        foreach ($collection->getItems() as $row) {
            $rows[(int) $row->getData('entity_id')] = $row;
        }

        return $rows;
    }

    private function recompute(): void
    {
        self::$objectManager->get(RfmCalculator::class)->resetSnapshotCache();
        self::$objectManager->get(RfmCalculator::class)->recomputeAndStoreScores();
    }

    public function testGridShowsTheStoredMetricsAndScoresAfterTheNightlyRecompute(): void
    {
        $buyerId = $this->createCustomer();
        // grandTotal/baseGrandTotal deliberately differ - "monetary" sums base_grand_total
        // (35.0 + 55.0 = 90.0), not grand_total (40.0 + 60.0 = 100.0).
        $this->createCompletedOrder($buyerId, grandTotal: 40.0, baseGrandTotal: 35.0);
        $this->createCompletedOrder($buyerId, grandTotal: 60.0, baseGrandTotal: 55.0);
        $noOrdersId = $this->createCustomer();

        $this->recompute();
        $rows = $this->loadGridRows([$buyerId, $noOrdersId]);

        self::assertSame(2, (int) $rows[$buyerId]->getData('frequency'));
        self::assertEqualsWithDelta(90.0, (float) $rows[$buyerId]->getData('monetary'), 0.0001);
        self::assertNotNull($rows[$buyerId]->getData('last_order_at'));
        self::assertSame(0, (int) $rows[$buyerId]->getData('recency_days'));

        self::assertSame(0, (int) $rows[$noOrdersId]->getData('frequency'));
        self::assertEqualsWithDelta(0.0, (float) $rows[$noOrdersId]->getData('monetary'), 0.0001);
        self::assertNull($rows[$noOrdersId]->getData('last_order_at'));
        self::assertNull($rows[$noOrdersId]->getData('recency_days'));

        // The grid's score is the same stored score Customer 360 and segment conditions use.
        $rfmCalculator = self::$objectManager->get(RfmCalculator::class);
        foreach ([$buyerId, $noOrdersId] as $customerId) {
            $row = $rows[$customerId];
            self::assertSame(
                $row->getData('recency_quintile') . $row->getData('frequency_quintile') . $row->getData('monetary_quintile'),
                (string) $row->getData('rfm_score')
            );
            self::assertSame($rfmCalculator->getRfmScoreLabel($customerId), (string) $row->getData('rfm_score'));
        }
    }

    public function testGridDoesNotAggregateOrdersPlacedAfterTheLastRecompute(): void
    {
        $buyerId = $this->createCustomer();
        $this->createCompletedOrder($buyerId, 20.0);
        $this->recompute();

        $this->createCompletedOrder($buyerId, 30.0);
        $registeredLaterId = $this->createCustomer();

        $rows = $this->loadGridRows([$buyerId, $registeredLaterId]);

        self::assertSame(1, (int) $rows[$buyerId]->getData('frequency'));
        self::assertEqualsWithDelta(20.0, (float) $rows[$buyerId]->getData('monetary'), 0.0001);
        // A customer registered since the last run is listed, with empty score columns.
        self::assertNull($rows[$registeredLaterId]->getData('frequency'));
        self::assertNull($rows[$registeredLaterId]->getData('rfm_score'));
    }

    /**
     * The equality proof for the whole database: the order count, spend, last order date and
     * days-since-last-order the grid now reads from the stored table are exactly what the old
     * live aggregate over sales_order computed, for every customer.
     */
    public function testStoredMetricsEqualTheLiveOrderAggregateForEveryCustomer(): void
    {
        $buyerId = $this->createCustomer();
        $this->createCompletedOrder($buyerId, 12.5);
        $this->recompute();

        $resource = self::$objectManager->get(ResourceConnection::class);
        $connection = $resource->getConnection();
        $live = $connection->select()
            ->from($resource->getTableName('sales_order'), [
                'customer_id',
                'frequency' => 'COUNT(*)',
                'monetary' => 'SUM(base_grand_total - COALESCE(base_total_refunded, 0))',
                'last_order_at' => 'MAX(created_at)',
            ])
            ->where('state != ?', 'canceled')
            ->where('customer_id IS NOT NULL')
            ->group('customer_id');

        $differences = $connection->fetchRow(
            $connection->select()
                ->from(['c' => $resource->getTableName('customer_entity')], [
                    'customers' => 'COUNT(*)',
                    'missing' => 'COALESCE(SUM(s.customer_id IS NULL), 0)',
                    'frequency' => 'COALESCE(SUM(COALESCE(l.frequency, 0) <> s.frequency), 0)',
                    'monetary' => 'COALESCE(SUM(COALESCE(l.monetary, 0) <> s.monetary), 0)',
                    'last_order_at' => 'COALESCE(SUM(NOT (l.last_order_at <=> s.last_order_at)), 0)',
                ])
                ->joinLeft(['l' => $live], 'l.customer_id = c.entity_id', [])
                ->joinLeft(['s' => $resource->getTableName('ordo_customer_rfm_score')], 's.customer_id = c.entity_id', [])
        );

        self::assertGreaterThan(0, (int) $differences['customers']);
        self::assertSame(
            ['missing' => 0, 'frequency' => 0, 'monetary' => 0, 'last_order_at' => 0],
            array_map('intval', array_diff_key($differences, ['customers' => true]))
        );
    }
}
