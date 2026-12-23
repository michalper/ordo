<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\CustomerInterfaceFactory;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\ObjectManagerInterface;
use Magento\Store\Model\StoreManagerInterface;
use Ordo\Automation\Cron\SendOfferExpiryReminders;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\ConsentManager;
use Ordo\Automation\Model\Cron\ReminderEmailSender;
use Ordo\Automation\Model\OfferRepository;
use Ordo\Automation\Model\ResourceModel\Offer as OfferResource;
use Ordo\Automation\Setup\Patch\Data\FillOfferReminderExpiryDates;
use PHPUnit\Framework\TestCase;

/**
 * One reminder per expiry date of an offer. The sender is a stub, so nothing is sent; the rows live
 * in one transaction that is rolled back.
 *
 * Run from the Magento root: vendor/bin/phpunit --bootstrap app/bootstrap.php
 * vendor/michalper/ordo/Test/Integration/OfferReminderAfterExtensionTest.php
 */
class OfferReminderAfterExtensionTest extends TestCase
{
    private static ObjectManagerInterface $objectManager;

    private AdapterInterface $connection;

    private ResourceConnection $resource;

    private int $offerId;

    /** @var list<string> expiry dates the reminders were about */
    private array $sentFor = [];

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
        self::assertNotNull($store);
        $customer = self::$objectManager->get(CustomerInterfaceFactory::class)->create();
        $customer->setEmail(uniqid('ordo-offer-', true) . '@example.com')
            ->setFirstname('Offer')
            ->setLastname('Reminder')
            ->setWebsiteId((int) $store->getWebsiteId());
        $saved = self::$objectManager->get(CustomerRepositoryInterface::class)->save($customer);

        $offerTable = $this->resource->getTableName('ordo_offer');
        $this->connection->delete($offerTable);
        $this->connection->insert($offerTable, [
            'customer_id' => (int) $saved->getId(),
            'reference' => uniqid('ordo-'),
            'status' => 'sent',
            'total' => 1234.5,
            'currency_code' => 'EUR',
            'expires_at' => $this->inDays(1),
        ]);
        $this->offerId = (int) $this->connection->lastInsertId($offerTable);
    }

    protected function tearDown(): void
    {
        $this->connection->rollBack();
    }

    public function testAnExtendedOfferIsRemindedAboutOnceForItsNewDate(): void
    {
        $this->runCron();
        $this->runCron();
        self::assertSame([$this->inDays(1)], $this->sentFor);

        $offer = self::$objectManager->create(OfferRepository::class)->getById($this->offerId);
        self::assertTrue(
            self::$objectManager->get(OfferResource::class)->claimSelfExtension($offer, $this->inDays(8), 0)
        );
        $this->runCron();
        self::assertCount(1, $this->sentFor, 'the new date is still far away');

        // The new date comes close: the reminder window is made wider instead of moving the clock.
        $this->runCron(leadDays: 8);
        $this->runCron(leadDays: 8);
        self::assertSame([$this->inDays(1), $this->inDays(8)], $this->sentFor);
    }

    public function testAnOfferClosedInTheMeantimeKeepsItsDate(): void
    {
        $offer = self::$objectManager->create(OfferRepository::class)->getById($this->offerId);
        $table = $this->resource->getTableName('ordo_offer');
        $this->connection->update($table, ['status' => 'accepted'], ['entity_id = ?' => $this->offerId]);

        self::assertFalse(
            self::$objectManager->get(OfferResource::class)->claimSelfExtension($offer, $this->inDays(8), 0)
        );
        self::assertSame($this->inDays(1), $this->connection->fetchOne(
            $this->connection->select()->from($table, 'expires_at')->where('entity_id = ?', $this->offerId)
        ));
    }

    public function testAReminderSentBeforeTheUpgradeIsNotRepeated(): void
    {
        $this->connection->insert($this->resource->getTableName('ordo_offer_reminder_log'), [
            'offer_id' => $this->offerId,
            'reminder_type' => 'expiring_soon',
        ]);
        self::$objectManager->create(FillOfferReminderExpiryDates::class)->apply();

        $this->runCron();

        self::assertSame([], $this->sentFor);
    }

    private function runCron(int $leadDays = 2): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isOfferReminderEnabled')->willReturn(true);
        $config->method('getOfferLeadDays')->willReturn($leadDays);
        $consent = $this->createStub(ConsentManager::class);
        $consent->method('hasTopicConsentForCustomers')->willReturn([]);
        $sender = $this->createStub(ReminderEmailSender::class);
        $sender->method('send')->willReturnCallback(function (string $template, array $vars): void {
            $this->sentFor[] = $vars['offer_expires_at'];
            self::assertSame('1,234.50', $vars['offer_total']);
        });

        self::$objectManager->create(SendOfferExpiryReminders::class, [
            'config' => $config,
            'consentManager' => $consent,
            'emailSender' => $sender,
        ])->execute();
    }

    private function inDays(int $days): string
    {
        return date('Y-m-d', (int) strtotime("+{$days} days"));
    }
}
