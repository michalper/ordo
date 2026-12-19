<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\CustomerInterfaceFactory;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\ObjectManagerInterface;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\PaymentFactory;
use Magento\Sales\Model\OrderFactory;
use Magento\Sales\Model\ResourceModel\Order as OrderResource;
use Magento\Store\Model\StoreManagerInterface;
use Ordo\Automation\Model\ChurnRisk\ChurnRiskCalculator;
use PHPUnit\Framework\TestCase;

/**
 * Real-DB coverage for ChurnRiskCalculator::getChurnRiskRatiosForAllCustomers() reading order
 * history one page of customers at a time. Five customers are created back to back, so with a
 * page size of 2 at least two page boundaries fall between them; the ratios must be exactly the
 * hand-computed ones, and exactly what one single page (the default size) returns.
 *
 * Run from the Magento root: vendor/bin/phpunit --bootstrap app/bootstrap.php
 * vendor/michalper/ordo/Test/Integration/ChurnRiskCalculatorCustomerPagingTest.php
 */
class ChurnRiskCalculatorCustomerPagingTest extends TestCase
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
        if ($this->orderIds !== []) {
            $resource = self::$objectManager->get(ResourceConnection::class);
            $resource->getConnection()->delete(
                $resource->getTableName('sales_order'),
                ['entity_id IN (?)' => $this->orderIds]
            );
        }
        foreach ($this->customerIds as $customerId) {
            self::$objectManager->get(CustomerRepositoryInterface::class)->deleteById($customerId);
        }
        $this->customerIds = [];
        $this->orderIds = [];
    }

    public function testRatiosAreTheSameWhenCustomersSpanSeveralPages(): void
    {
        // Each customer: days-ago of each completed order, then of each canceled one.
        $a = $this->createCustomerWithOrders([90, 60, 30]);
        $b = $this->createCustomerWithOrders([100, 80, 40]);
        $c = $this->createCustomerWithOrders([25]);
        $d = $this->createCustomerWithOrders([130, 70, 65]);
        $e = $this->createCustomerWithOrders([60, 45, 30], [5]);

        $expected = [
            // Median interval 30, last order 30 days ago.
            $a => 1.0,
            // Intervals 20 and 40 -> median 30, last order 40 days ago.
            $b => 40 / 30,
            // $c has a single order - no baseline.
            // Intervals 60 and 5 -> median 32.5, last order 65 days ago.
            $d => 2.0,
            // The canceled order 5 days ago is ignored: median 15, last order 30 days ago.
            $e => 2.0,
        ];

        $paged = $this->ratiosForTestCustomers(2);
        self::assertSame(array_keys($expected), array_keys($paged));
        self::assertArrayNotHasKey($c, $paged);
        foreach ($expected as $customerId => $ratio) {
            self::assertEqualsWithDelta($ratio, $paged[$customerId], 0.000001);
        }

        self::assertSame($paged, $this->ratiosForTestCustomers(null));
    }

    /**
     * @return array<int, float>
     */
    private function ratiosForTestCustomers(?int $pageSize): array
    {
        $arguments = ['dateTime' => $this->fixedNow()];
        if ($pageSize !== null) {
            $arguments['customerPageSize'] = $pageSize;
        }
        $calculator = self::$objectManager->create(ChurnRiskCalculator::class, $arguments);

        return array_intersect_key(
            $calculator->getChurnRiskRatiosForAllCustomers(),
            array_flip($this->customerIds)
        );
    }

    /**
     * "Now" pinned to today 10:00 UTC - the same time of day every order is placed at - so
     * elapsed days are whole numbers and the expected ratios exact.
     */
    private function fixedNow(): DateTime
    {
        $now = (int) strtotime(gmdate('Y-m-d') . ' 10:00:00 UTC');

        return new class ($now) extends DateTime {
            public function __construct(private readonly int $now)
            {
            }

            /**
             * @param mixed $input
             */
            public function gmtTimestamp($input = null): int
            {
                return $this->now;
            }
        };
    }

    /**
     * @param int[] $completedDaysAgo
     * @param int[] $canceledDaysAgo
     */
    private function createCustomerWithOrders(array $completedDaysAgo, array $canceledDaysAgo = []): int
    {
        $customer = self::$objectManager->get(CustomerInterfaceFactory::class)->create();
        $customer->setEmail('ordo-churn-paging-test-' . uniqid('', true) . '@example.test');
        $customer->setFirstname('Churn');
        $customer->setLastname('Paging');
        $customer->setWebsiteId((int) self::$objectManager->get(StoreManagerInterface::class)->getWebsite()->getId());
        $customerId = (int) self::$objectManager->get(CustomerRepositoryInterface::class)->save($customer)->getId();
        $this->customerIds[] = $customerId;

        foreach ([Order::STATE_COMPLETE => $completedDaysAgo, Order::STATE_CANCELED => $canceledDaysAgo] as $state => $daysAgoList) {
            foreach ($daysAgoList as $daysAgo) {
                $this->createOrder($customerId, $state, $daysAgo);
            }
        }

        return $customerId;
    }

    private function createOrder(int $customerId, string $state, int $daysAgo): void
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

        $resource = self::$objectManager->get(ResourceConnection::class);
        $resource->getConnection()->update(
            $resource->getTableName('sales_order'),
            ['created_at' => gmdate('Y-m-d', (int) strtotime(gmdate('Y-m-d') . ' -' . $daysAgo . ' days UTC')) . ' 10:00:00'],
            ['entity_id = ?' => $orderId]
        );
    }
}
