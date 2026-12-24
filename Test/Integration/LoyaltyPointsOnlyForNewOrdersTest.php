<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Customer\Model\CustomerFactory;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\Config\ReinitableConfigInterface;
use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\ObjectManagerInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Ordo\Automation\Model\LoyaltyPointsManager;
use PHPUnit\Framework\TestCase;

/**
 * An order earns points when it is placed. One from before the programme was switched on earns none
 * when it is changed later. Real saves in a transaction that is rolled back.
 *
 * Run from the Magento root: vendor/bin/phpunit --bootstrap app/bootstrap.php
 * vendor/michalper/ordo/Test/Integration/LoyaltyPointsOnlyForNewOrdersTest.php
 */
class LoyaltyPointsOnlyForNewOrdersTest extends TestCase
{
    private static ObjectManagerInterface $objectManager;

    private int $customerId;

    public static function setUpBeforeClass(): void
    {
        require_once BP . '/app/bootstrap.php';
        self::$objectManager = Bootstrap::create(BP, $_SERVER)->getObjectManager();
        self::$objectManager->get(State::class)->setAreaCode('adminhtml');
    }

    protected function setUp(): void
    {
        self::$objectManager->get(ResourceConnection::class)->getConnection()->beginTransaction();
        $customer = self::$objectManager->get(CustomerFactory::class)->create();
        $customer->setEmail(uniqid('loyalty-new-', true) . '@example.com')->setFirstname('Loyalty')->setLastname('New')
            ->setWebsiteId(1)->save();
        $this->customerId = (int) $customer->getId();
    }

    protected function tearDown(): void
    {
        self::$objectManager->get(ResourceConnection::class)->getConnection()->rollBack();
        self::$objectManager->get(ReinitableConfigInterface::class)->reinit();
    }

    public function testAnOrderEarnsPointsOnlyWhenItIsPlaced(): void
    {
        $this->switchLoyalty(false);
        $old = $this->placeOrder();

        $this->switchLoyalty(true);
        $loaded = self::$objectManager->create(Order::class)->load($old->getId());
        $loaded->setData('customer_note', 'changed later')->save();
        $old->setData('customer_note', 'changed again')->save();
        self::assertSame(0, $this->balance(), 'an order from before the programme');

        $new = $this->placeOrder();
        self::assertSame(10, $this->balance());

        $new->setData('customer_note', 'changed later')->save();
        self::assertSame(10, $this->balance(), 'points once per order');
    }

    public function testAnOrderPlacedInTheAdminUsesTheSettingsOfItsStore(): void
    {
        $this->switchLoyalty(false);
        $writer = self::$objectManager->get(WriterInterface::class);
        $writer->save('ordo_automation/loyalty_points/enabled', '1', ScopeInterface::SCOPE_STORES, 1);
        $writer->save('ordo_automation/loyalty_points/points_per_dollar', '3', ScopeInterface::SCOPE_STORES, 1);
        self::$objectManager->get(ReinitableConfigInterface::class)->reinit();
        $storeManager = self::$objectManager->get(StoreManagerInterface::class);
        $current = $storeManager->getStore()->getId();
        $storeManager->setCurrentStore(Store::DEFAULT_STORE_ID);

        try {
            $this->placeOrder();
        } finally {
            $storeManager->setCurrentStore($current);
        }

        self::assertSame(30, $this->balance());
    }

    private function balance(): int
    {
        return self::$objectManager->get(LoyaltyPointsManager::class)->getBalance($this->customerId);
    }

    private function switchLoyalty(bool $on): void
    {
        $writer = self::$objectManager->get(WriterInterface::class);
        $writer->save('ordo_automation/loyalty_points/enabled', (string) (int) $on);
        $writer->save('ordo_automation/loyalty_points/points_per_dollar', '1');
        self::$objectManager->get(ReinitableConfigInterface::class)->reinit();
    }

    private function placeOrder(): Order
    {
        $order = self::$objectManager->create(Order::class);
        $order->setIncrementId('LOYAL' . random_int(100000, 999999))
            ->setStoreId(1)
            ->setCustomerId($this->customerId)
            ->setBaseGrandTotal(10);
        // Not chained: setPayment() returns the payment.
        $order->setPayment(self::$objectManager->create(Payment::class)->setMethod('checkmo'));

        return $order->save();
    }
}
