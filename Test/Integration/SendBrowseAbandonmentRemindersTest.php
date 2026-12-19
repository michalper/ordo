<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\Config\ReinitableConfigInterface;
use Magento\Framework\App\Config\Storage\WriterInterface as ConfigWriter;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\ObjectManagerInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use Ordo\Automation\Cron\SendBrowseAbandonmentReminders;
use PHPUnit\Framework\TestCase;

/**
 * Proves Cron\SendBrowseAbandonmentReminders' cap counts reminders actually sent, against real
 * `ordo_visitor_event`/`ordo_browse_abandoned_reminder_log` rows: the select LEFT JOINs the log
 * onto every product_view row, so a customer who viewed the same product several times used to
 * have each sent reminder counted once per view - and a follow-up reminder never went out.
 *
 * No transactional rollback (see magento-integration-test-lite) - tearDown() deletes the event
 * and reminder-log rows this test created, tearDownAfterClass() the config it set.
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
    }

    public static function tearDownAfterClass(): void
    {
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
