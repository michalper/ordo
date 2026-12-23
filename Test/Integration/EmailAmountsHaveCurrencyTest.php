<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Catalog\Model\Product;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\CustomerInterfaceFactory;
use Magento\Directory\Model\Currency;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\ObjectManagerInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Ordo\Automation\Cron\SendAbandonedCartReminders;
use Ordo\Automation\Cron\SendCreditLimitAlerts;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\CampaignDispatcher;
use Ordo\Automation\Model\ConsentManager;
use Ordo\Automation\Model\CreditLimitCalculator;
use Ordo\Automation\Model\Cron\ReminderEmailSender;
use Ordo\Automation\Model\PriceWatch\GuestPriceWatchNotifier;
use PHPUnit\Framework\TestCase;

/**
 * Amounts reach the emails with their currency, formatted by Magento's real currency model. The
 * sender is a stub, so nothing is sent; the rows live in one transaction that is rolled back.
 *
 * Run from the Magento root: vendor/bin/phpunit --bootstrap app/bootstrap.php
 * vendor/michalper/ordo/Test/Integration/EmailAmountsHaveCurrencyTest.php
 */
class EmailAmountsHaveCurrencyTest extends TestCase
{
    /** Above every other cart in the database, so the run sees this test's cart only. */
    private const float CART_SUBTOTAL = 87654321.5;

    private static ObjectManagerInterface $objectManager;

    private AdapterInterface $connection;

    private ResourceConnection $resource;

    private Store $store;

    private int $customerId;

    /** @var list<array<string, mixed>> */
    private array $sentVars = [];

    public static function setUpBeforeClass(): void
    {
        require_once BP . '/app/bootstrap.php';
        self::$objectManager = Bootstrap::create(BP, $_SERVER)->getObjectManager();
        self::$objectManager->get(State::class)->setAreaCode('crontab');
    }

    protected function setUp(): void
    {
        $this->resource = self::$objectManager->get(ResourceConnection::class);
        $this->connection = $this->resource->getConnection();
        $this->connection->beginTransaction();

        $store = self::$objectManager->get(StoreManagerInterface::class)->getDefaultStoreView();
        self::assertInstanceOf(Store::class, $store);
        $this->store = $store;
        $customer = self::$objectManager->get(CustomerInterfaceFactory::class)->create();
        $customer->setEmail(uniqid('ordo-amounts-', true) . '@example.com')
            ->setFirstname('Email')
            ->setLastname('Amounts')
            ->setStoreId((int) $store->getId())
            ->setWebsiteId((int) $store->getWebsiteId());
        $saved = self::$objectManager->get(CustomerRepositoryInterface::class)->save($customer);
        $this->customerId = (int) $saved->getId();
    }

    protected function tearDown(): void
    {
        $this->connection->rollBack();
    }

    public function testCartReminderShowsTheCartCurrencyAndCampaignsStillGetANumber(): void
    {
        // A currency the store does not use by default: the cart's own one has to win.
        $currency = $this->store->getBaseCurrencyCode() === 'EUR' ? 'USD' : 'EUR';
        $this->connection->insert($this->resource->getTableName('quote'), [
            'store_id' => (int) $this->store->getId(),
            'customer_id' => $this->customerId,
            'customer_email' => 'ordo-amounts@example.com',
            'is_active' => 1,
            'items_count' => 1,
            'subtotal' => self::CART_SUBTOTAL,
            'base_subtotal' => self::CART_SUBTOTAL,
            'quote_currency_code' => $currency,
            'updated_at' => date('Y-m-d H:i:s', time() - 7200),
        ]);
        $config = $this->createStub(Config::class);
        $config->method('isAbandonedCartEnabled')->willReturn(true);
        $config->method('getAbandonedCartDelayMinutes')->willReturn(60);
        $config->method('getAbandonedCartMinSubtotal')->willReturn(self::CART_SUBTOTAL);
        $config->method('getAbandonedCartMaxReminders')->willReturn(1);
        $config->method('getAbandonedCartMaxAgeDays')->willReturn(1);
        $consent = $this->createStub(ConsentManager::class);
        $consent->method('hasTopicConsentForCustomers')->willReturn([$this->customerId => true]);
        $dispatcher = $this->createMock(CampaignDispatcher::class);
        $dispatcher->expects(self::once())->method('dispatch')->with('cart_abandoned', [
            'customer_id' => $this->customerId,
            'cart_subtotal' => self::CART_SUBTOTAL,
        ]);

        self::$objectManager->create(SendAbandonedCartReminders::class, [
            'config' => $config,
            'reminderEmailSender' => $this->capturingSender(),
            'campaignDispatcher' => $dispatcher,
            'consentManager' => $consent,
        ])->execute();

        self::assertCount(1, $this->sentVars);
        $this->assertAmount('87,654,321.50', $currency, $this->sentVars[0]['cart_subtotal']);
    }

    public function testCreditLimitAlertShowsTheBaseCurrency(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isCreditLimitAlertEnabled')->willReturn(true);
        $config->method('getCreditLimitWarningThreshold')->willReturn(80);
        $config->method('getCreditLimitAlertCooldownDays')->willReturn(7);
        $calculator = $this->createStub(CreditLimitCalculator::class);
        $calculator->method('getCreditLimitsByCustomer')->willReturn([$this->customerId => 5000.0]);
        $calculator->method('getUsedCreditForCustomers')->willReturn([$this->customerId => 4275.5]);

        self::$objectManager->create(SendCreditLimitAlerts::class, [
            'config' => $config,
            'creditLimitCalculator' => $calculator,
            'emailSender' => $this->capturingSender(),
        ])->execute();

        self::assertCount(1, $this->sentVars);
        $this->assertAmount('4,275.50', $this->store->getBaseCurrencyCode(), $this->sentVars[0]['used_credit']);
        $this->assertAmount('5,000.00', $this->store->getBaseCurrencyCode(), $this->sentVars[0]['credit_limit']);
    }

    public function testGuestPriceAlertShowsTheBaseCurrency(): void
    {
        self::$objectManager->create(GuestPriceWatchNotifier::class, [
            'reminderEmailSender' => $this->capturingSender(),
        ])->notify(
            'ordo-amounts@example.com',
            self::$objectManager->create(Product::class),
            'price_drop',
            ['new_price' => 1019.9]
        );

        $this->assertAmount('1,019.90', $this->store->getBaseCurrencyCode(), $this->sentVars[0]['message']);
    }

    private function capturingSender(): ReminderEmailSender
    {
        $sender = $this->createStub(ReminderEmailSender::class);
        $sender->method('getStore')->willReturn($this->store);
        $sender->method('send')->willReturnCallback(function (string $template, array $vars): void {
            $this->sentVars[] = $vars;
        });

        return $sender;
    }

    private function assertAmount(string $usNumber, string $currencyCode, mixed $text): void
    {
        self::assertIsString($text);
        // Separators depend on the install's locale, so the digits and the currency are compared.
        self::assertStringContainsString(
            preg_replace('/\D/', '', $usNumber),
            (string) preg_replace('/\D/', '', $text)
        );
        $symbol = self::$objectManager->create(Currency::class)
            ->load($currencyCode)
            ->getCurrencySymbol() ?: $currencyCode;
        self::assertStringContainsString($symbol, $text);
    }
}
