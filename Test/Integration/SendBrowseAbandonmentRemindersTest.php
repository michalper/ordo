<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\CacheInterface;
use Magento\Framework\App\Config\ReinitableConfigInterface;
use Magento\Framework\App\Config\Storage\WriterInterface as ConfigWriter;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\ObjectManagerInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use Ordo\Automation\Cron\SendBrowseAbandonmentReminders;
use Ordo\Automation\Model\CampaignDispatcher;
use Ordo\Automation\Model\CampaignFactory;
use Ordo\Automation\Model\CampaignTriggerFactory;
use Ordo\Automation\Model\ResourceModel\Campaign as CampaignResource;
use Ordo\Automation\Model\ResourceModel\Campaign\Trigger as CampaignTriggerResource;
use PHPUnit\Framework\TestCase;

/**
 * Proves Cron\SendBrowseAbandonmentReminders' cap counts reminders actually sent, against real
 * `ordo_visitor_event`/`ordo_browse_abandoned_reminder_log` rows: the select LEFT JOINs the log
 * onto every product_view row, so a customer who viewed the same product several times used to
 * have each sent reminder counted once per view - and a follow-up reminder never went out.
 *
 * The cron only runs while a campaign listens for browse_abandoned, so the class sets one up (no
 * actions - only the log rows are checked).
 *
 * No transactional rollback (see magento-integration-test-lite) - tearDown() deletes the event
 * and reminder-log rows this test created, tearDownAfterClass() the config and campaign it set.
 *
 * Run from the Magento root: vendor/bin/phpunit --bootstrap app/bootstrap.php
 * vendor/michalper/ordo/Test/Integration/SendBrowseAbandonmentRemindersTest.php
 */
class SendBrowseAbandonmentRemindersTest extends TestCase
{
    private const string EVENT_TABLE = 'ordo_visitor_event';
    private const string LOG_TABLE = 'ordo_browse_abandoned_reminder_log';
    private const array CONFIG = [
        'ordo_automation/browse_abandonment/enabled' => 1,
        'ordo_automation/browse_abandonment/delay_minutes' => 60,
        'ordo_automation/browse_abandonment/max_reminders' => 2,
    ];

    private static ObjectManagerInterface $objectManager;

    private static int $campaignId;

    private int $customerId;
    private string $sku;

    public static function setUpBeforeClass(): void
    {
        require_once BP . '/app/bootstrap.php';
        $bootstrap = Bootstrap::create(BP, $_SERVER);
        self::$objectManager = $bootstrap->getObjectManager();
        self::$objectManager->get(State::class)->setAreaCode('adminhtml');

        $storeId = self::$objectManager->get(StoreManagerInterface::class)->getStore()->getId();
        foreach (self::CONFIG as $path => $value) {
            self::$objectManager->get(ConfigWriter::class)
                ->save($path, $value, ScopeInterface::SCOPE_STORES, $storeId);
        }
        self::$objectManager->get(ReinitableConfigInterface::class)->reinit();

        $campaign = self::$objectManager->get(CampaignFactory::class)->create();
        $campaign->setName('Integration test browse-abandonment campaign ' . uniqid('', true));
        $campaign->setEnabled(true);
        self::$objectManager->get(CampaignResource::class)->save($campaign);
        self::$campaignId = (int) $campaign->getEntityId();

        $trigger = self::$objectManager->get(CampaignTriggerFactory::class)->create();
        $trigger->setData(['campaign_id' => self::$campaignId, 'trigger_event' => 'browse_abandoned']);
        self::$objectManager->get(CampaignTriggerResource::class)->save($trigger);
        self::$objectManager->get(CacheInterface::class)->clean([CampaignDispatcher::CACHE_TAG]);
    }

    public static function tearDownAfterClass(): void
    {
        $campaignResource = self::$objectManager->get(CampaignResource::class);
        $campaign = self::$objectManager->get(CampaignFactory::class)->create();
        $campaignResource->load($campaign, self::$campaignId);
        if ($campaign->getEntityId()) {
            $campaignResource->delete($campaign);
        }
        self::$objectManager->get(CacheInterface::class)->clean([CampaignDispatcher::CACHE_TAG]);

        $storeId = self::$objectManager->get(StoreManagerInterface::class)->getStore()->getId();
        foreach (array_keys(self::CONFIG) as $path) {
            self::$objectManager->get(ConfigWriter::class)
                ->delete($path, ScopeInterface::SCOPE_STORES, $storeId);
        }
        self::$objectManager->get(ReinitableConfigInterface::class)->reinit();
    }

    protected function setUp(): void
    {
        // A customer id no real customer has, so the "ordered since" check and the log rows only
        // ever see this test's own data.
        $this->customerId = random_int(900_000_000, 999_999_999);
        $this->sku = 'ordo-browse-abandonment-test-' . uniqid('', true);
    }

    protected function tearDown(): void
    {
        $resourceConnection = self::$objectManager->get(ResourceConnection::class);
        $connection = $resourceConnection->getConnection();
        foreach ([self::EVENT_TABLE, self::LOG_TABLE] as $table) {
            $connection->delete(
                $resourceConnection->getTableName($table),
                ['customer_id = ?' => $this->customerId]
            );
        }
    }

    public function testSendsTheFollowUpReminderWhenTheProductWasViewedSeveralTimes(): void
    {
        // Three views of the same product, all past the delay, and one reminder sent a day ago -
        // one below the cap of two, so the second reminder is due.
        foreach ([72, 48, 30] as $hoursAgo) {
            $this->insertProductView($hoursAgo);
        }
        $this->insertSentReminder(hoursAgo: 24);

        self::$objectManager->create(SendBrowseAbandonmentReminders::class)->execute();

        self::assertSame(
            2,
            $this->countSentReminders(),
            'One reminder sent with a cap of two must let the follow-up go, however many times the'
                . ' product was viewed.'
        );
    }

    public function testStopsAtTheCapWhenTheProductWasViewedSeveralTimes(): void
    {
        foreach ([72, 48, 30] as $hoursAgo) {
            $this->insertProductView($hoursAgo);
        }
        $this->insertSentReminder(hoursAgo: 26);
        $this->insertSentReminder(hoursAgo: 24);

        self::$objectManager->create(SendBrowseAbandonmentReminders::class)->execute();

        self::assertSame(2, $this->countSentReminders(), 'Two reminders sent is the cap - no third one.');
    }

    private function insertProductView(int $hoursAgo): void
    {
        $resourceConnection = self::$objectManager->get(ResourceConnection::class);
        $resourceConnection->getConnection()->insert($resourceConnection->getTableName(self::EVENT_TABLE), [
            'visitor_id' => 'ordo-it-' . $this->customerId,
            'customer_id' => $this->customerId,
            'event_type' => 'product_view',
            'event_key' => $this->sku,
            'created_at' => date('Y-m-d H:i:s', time() - $hoursAgo * 3600),
        ]);
    }

    private function insertSentReminder(int $hoursAgo): void
    {
        $resourceConnection = self::$objectManager->get(ResourceConnection::class);
        $resourceConnection->getConnection()->insert($resourceConnection->getTableName(self::LOG_TABLE), [
            'customer_id' => $this->customerId,
            'event_key' => $this->sku,
            'sent_at' => date('Y-m-d H:i:s', time() - $hoursAgo * 3600),
        ]);
    }

    private function countSentReminders(): int
    {
        $resourceConnection = self::$objectManager->get(ResourceConnection::class);
        $connection = $resourceConnection->getConnection();

        return (int) $connection->fetchOne(
            $connection->select()
                ->from($resourceConnection->getTableName(self::LOG_TABLE), ['COUNT(*)'])
                ->where('customer_id = ?', $this->customerId)
        );
    }
}
