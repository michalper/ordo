<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\ObjectManagerInterface;
use Ordo\Automation\Model\CampaignOutcomeLogger;
use Ordo\Automation\Model\TriggerOutcomeLogger;
use PHPUnit\Framework\TestCase;

/**
 * Real-database coverage of which sends an order may be credited to: the observers call
 * markActed() on every save of an order, including an old one that is invoiced or shipped after
 * the send. Each test runs in one transaction that is rolled back.
 *
 * Run from the Magento root: vendor/bin/phpunit --bootstrap app/bootstrap.php
 * vendor/michalper/ordo/Test/Integration/OutcomeCreditedOnlyToLaterOrdersTest.php
 */
class OutcomeCreditedOnlyToLaterOrdersTest extends TestCase
{
    private static ObjectManagerInterface $objectManager;

    private ResourceConnection $resource;
    private AdapterInterface $connection;
    private int $customerId;
    private int $campaignId;

    public static function setUpBeforeClass(): void
    {
        require_once BP . '/app/bootstrap.php';
        self::$objectManager = Bootstrap::create(BP, $_SERVER)->getObjectManager();
    }

    protected function setUp(): void
    {
        $this->resource = self::$objectManager->get(ResourceConnection::class);
        $this->connection = $this->resource->getConnection();
        $this->connection->beginTransaction();
        $this->customerId = $this->insert('customer_entity', ['email' => uniqid('credit-', true) . '@example.com']);
        $this->campaignId = $this->insert('ordo_campaign', ['name' => 'Outcome credit test']);
    }

    protected function tearDown(): void
    {
        $this->connection->rollBack();
    }

    public function testSavingAnOlderOrderAgainDoesNotCreditIt(): void
    {
        $order = $this->order('-2 days');
        $this->reminder('-1 hour');
        $this->campaignSend('-1 hour');

        $this->markBoth($order);

        self::assertSame([null, null], $this->creditedOrders());
    }

    public function testAnOrderPlacedAfterTheSendIsCredited(): void
    {
        $this->reminder('-2 days');
        $this->campaignSend('-2 days');
        $order = $this->order('-1 hour');

        $this->markBoth($order);

        self::assertSame([$order, $order], $this->creditedOrders());
    }

    public function testASendDelayedByTheQueueStillCreditsTheOrderPlacedAfterItsTrigger(): void
    {
        $triggerOrder = $this->order('-2 hours');
        $nextOrder = $this->order('-1 hour');

        self::$objectManager->get(CampaignOutcomeLogger::class)
            ->logSent($this->campaignId, null, $this->customerId, $triggerOrder);

        self::assertSame($nextOrder, $this->creditedOrder('ordo_campaign_outcome_log'));
    }

    public function testSavingTheOrderThatTriggeredTheSendDoesNotCreditIt(): void
    {
        $order = $this->order('-1 hour');
        $this->campaignSend('-1 hour', $order);

        self::$objectManager->get(CampaignOutcomeLogger::class)->markActed($this->customerId, $order);

        self::assertNull($this->creditedOrder('ordo_campaign_outcome_log'));
    }

    private function markBoth(int $orderId): void
    {
        self::$objectManager->get(TriggerOutcomeLogger::class)->markActed($this->customerId, $orderId);
        self::$objectManager->get(CampaignOutcomeLogger::class)->markActed($this->customerId, $orderId);
    }

    /**
     * @return array{0: int|null, 1: int|null}
     */
    private function creditedOrders(): array
    {
        return [
            $this->creditedOrder('ordo_trigger_outcome_log'),
            $this->creditedOrder('ordo_campaign_outcome_log'),
        ];
    }

    private function creditedOrder(string $table): ?int
    {
        $orderId = $this->connection->fetchOne(
            $this->connection->select()
                ->from($this->resource->getTableName($table), ['order_id'])
                ->where('customer_id = ?', $this->customerId)
        );

        return is_numeric($orderId) ? (int) $orderId : null;
    }

    private function order(string $when): int
    {
        return $this->insert(
            'sales_order',
            ['customer_id' => $this->customerId, 'created_at' => $this->at($when)]
        );
    }

    private function reminder(string $when): void
    {
        $this->insert('ordo_trigger_outcome_log', [
            'trigger_type' => TriggerOutcomeLogger::TRIGGER_WIN_BACK,
            'customer_id' => $this->customerId,
            'sent_at' => $this->at($when),
        ]);
    }

    private function campaignSend(string $when, ?int $triggerOrderId = null): void
    {
        $this->insert('ordo_campaign_outcome_log', [
            'campaign_id' => $this->campaignId,
            'customer_id' => $this->customerId,
            'sent_at' => $this->at($when),
            'trigger_order_id' => $triggerOrderId,
        ]);
    }

    private function at(string $when): string
    {
        return gmdate('Y-m-d H:i:s', (int) strtotime($when));
    }

    /**
     * @param array<string, mixed> $row
     */
    private function insert(string $table, array $row): int
    {
        $this->connection->insert($this->resource->getTableName($table), $row);

        return (int) $this->connection->lastInsertId();
    }
}
