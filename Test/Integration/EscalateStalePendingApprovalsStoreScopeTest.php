<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\Config\ReinitableConfigInterface;
use Magento\Framework\App\Config\Storage\WriterInterface as ConfigWriter;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\ObjectManagerInterface;
use Magento\Framework\Registry;
use Magento\Sales\Model\Order;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Ordo\Automation\Cron\EscalateStalePendingApprovals;
use Ordo\Automation\Model\Cron\ReminderEmailSender;
use Ordo\Automation\Setup\Patch\Data\AddPendingApprovalOrderStatus;
use Ordo\Automation\Test\Integration\Fixture\RecordingTransportBuilder;
use PHPUnit\Framework\TestCase;

/**
 * Order approval switched on for one non-default store view only (nothing at default scope):
 * held orders in that store must still escalate once stale. The cron used to read its settings
 * without a store, i.e. for the default store view, so it stopped at its first line and these
 * approvals sat pending forever.
 *
 * Real DI/DB, no mocks. The test creates its own extra store view (so it doesn't depend on the
 * install having one), then inserts a real order row and approval row directly (the cron only
 * reads the approval plus the order's store/total/increment id); tearDown() deletes all of it,
 * including the store-scope config.
 *
 * Run from the Magento root: vendor/bin/phpunit --bootstrap app/bootstrap.php
 * vendor/michalper/ordo/Test/Integration/EscalateStalePendingApprovalsStoreScopeTest.php
 */
class EscalateStalePendingApprovalsStoreScopeTest extends TestCase
{
    private const string CONFIG_PATH_ENABLED = 'ordo_b2b/order_approval/enabled';
    private const string CONFIG_PATH_ESCALATION_DAYS = 'ordo_b2b/order_approval/escalation_days';

    private static ObjectManagerInterface $objectManager;

    private Store $store;
    private int $storeId;
    private ?int $orderId = null;

    public static function setUpBeforeClass(): void
    {
        require_once BP . '/app/bootstrap.php';
        $bootstrap = Bootstrap::create(BP, $_SERVER);
        self::$objectManager = $bootstrap->getObjectManager();
        self::$objectManager->get(State::class)->setAreaCode('crontab');
        self::$objectManager->get(Registry::class)->register('isSecureArea', true);
    }

    protected function setUp(): void
    {
        $storeManager = self::$objectManager->get(StoreManagerInterface::class);
        $defaultStore = $storeManager->getDefaultStoreView();
        $this->store = self::$objectManager->create(Store::class);
        $this->store->setCode('ordo_approval_scope_' . bin2hex(random_bytes(4)));
        $this->store->setName('Ordo approval scope test');
        $this->store->setWebsiteId((int) $defaultStore->getWebsiteId());
        $this->store->setGroupId((int) $defaultStore->getStoreGroupId());
        $this->store->setIsActive(1);
        $this->store->save();
        $storeManager->reinitStores();
        $this->storeId = (int) $this->store->getId();

        $writer = self::$objectManager->get(ConfigWriter::class);
        $writer->save(self::CONFIG_PATH_ENABLED, 1, ScopeInterface::SCOPE_STORES, $this->storeId);
        $writer->save(self::CONFIG_PATH_ESCALATION_DAYS, 1, ScopeInterface::SCOPE_STORES, $this->storeId);
        self::$objectManager->get(ReinitableConfigInterface::class)->reinit();
    }

    protected function tearDown(): void
    {
        $resource = self::$objectManager->get(ResourceConnection::class);
        $connection = $resource->getConnection();
        if ($this->orderId !== null) {
            $connection->delete($resource->getTableName('ordo_order_approval'), ['order_id = ?' => $this->orderId]);
            $connection->delete($resource->getTableName('sales_order'), ['entity_id = ?' => $this->orderId]);
            $this->orderId = null;
        }

        $writer = self::$objectManager->get(ConfigWriter::class);
        $writer->delete(self::CONFIG_PATH_ENABLED, ScopeInterface::SCOPE_STORES, $this->storeId);
        $writer->delete(self::CONFIG_PATH_ESCALATION_DAYS, ScopeInterface::SCOPE_STORES, $this->storeId);
        self::$objectManager->get(ReinitableConfigInterface::class)->reinit();
        $this->store->delete();
        self::$objectManager->get(StoreManagerInterface::class)->reinitStores();
    }

    public function testEscalatesAStaleApprovalWhenApprovalIsEnabledOnlyForTheOrdersStore(): void
    {
        self::assertSame(
            [1, [['approver@example.com', '']]],
            $this->escalateOrder(Order::STATE_NEW, AddPendingApprovalOrderStatus::STATUS_PENDING_APPROVAL)
        );
    }

    public function testNobodyIsAskedToApproveAnOrderThatWasCanceledInTheAdmin(): void
    {
        self::assertSame([0, []], $this->escalateOrder(Order::STATE_CANCELED, Order::STATE_CANCELED));
    }

    /**
     * @return array{0: int, 1: array<int, mixed>} the reminders counted on the approval and who got one
     */
    private function escalateOrder(string $state, string $status): array
    {
        $resource = self::$objectManager->get(ResourceConnection::class);
        $connection = $resource->getConnection();

        $connection->insert($resource->getTableName('sales_order'), [
            'grand_total' => 500.0,
            'state' => $state,
            'status' => $status,
            'store_id' => $this->storeId,
            'created_at' => date('Y-m-d H:i:s', time() - 3 * 86400),
            'increment_id' => 'ORDOTEST-' . uniqid('', true),
        ]);
        $this->orderId = (int) $connection->lastInsertId($resource->getTableName('sales_order'));

        $approvalTable = $resource->getTableName('ordo_order_approval');
        $connection->insert($approvalTable, [
            'order_id' => $this->orderId,
            'admin_email' => 'approver@example.com',
            'token' => bin2hex(random_bytes(16)),
            'status' => 'pending',
            // Older than the store's 1-day escalation window.
            'created_at' => date('Y-m-d H:i:s', time() - 3 * 86400),
        ]);

        // Recording transport instead of a real SMTP send: CI has no mail server, so a real send
        // throws, the claim is rolled back and reminders_sent stays 0 - same pattern as
        // CampaignSendEmailActionTest.
        $recordingBuilder = self::$objectManager->create(RecordingTransportBuilder::class);
        $emailSender = self::$objectManager->create(ReminderEmailSender::class, [
            'transportBuilder' => $recordingBuilder,
        ]);
        self::$objectManager->create(EscalateStalePendingApprovals::class, [
            'reminderEmailSender' => $emailSender,
        ])->execute();

        $remindersSent = (int) $connection->fetchOne(
            $connection->select()->from($approvalTable, ['reminders_sent'])->where('order_id = ?', $this->orderId)
        );

        return [$remindersSent, $recordingBuilder->calls['to'] ?? []];
    }
}
