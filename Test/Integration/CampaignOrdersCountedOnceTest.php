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
 * One order placed after several messages is one conversion with its own value once, and a canceled
 * order is none. Each test runs in one transaction that is rolled back.
 *
 * Run from the Magento root: vendor/bin/phpunit --bootstrap app/bootstrap.php
 * vendor/michalper/ordo/Test/Integration/CampaignOrdersCountedOnceTest.php
 */
class CampaignOrdersCountedOnceTest extends TestCase
{
    private static ObjectManagerInterface $objectManager;

    private ResourceConnection $resource;
    private AdapterInterface $connection;
    private int $customerId;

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
        $this->customerId = $this->insert('customer_entity', ['email' => uniqid('once-', true) . '@example.com']);
    }

    protected function tearDown(): void
    {
        $this->connection->rollBack();
    }

    public function testAnOrderAfterMessagesOfTwoCampaignsCountsOncePerCampaignAndOnceInTotal(): void
    {
        $logger = self::$objectManager->get(CampaignOutcomeLogger::class);
        $first = $this->insert('ordo_campaign', ['name' => 'Counted once A']);
        $second = $this->insert('ordo_campaign', ['name' => 'Counted once B']);
        $from = new \DateTimeImmutable('-7 days', new \DateTimeZone('UTC'));
        $to = new \DateTimeImmutable('+1 minute', new \DateTimeZone('UTC'));
        $before = [$logger->getOrderTotals(), $logger->getOrderTotalsForWindow($from, $to)];

        foreach (['-3 days' => $first, '-2 days' => $first, '-1 day' => $first, '-5 hours' => $second] as $when => $id) {
            $this->insert('ordo_campaign_outcome_log', [
                'campaign_id' => $id,
                'customer_id' => $this->customerId,
                'sent_at' => $this->at($when),
            ]);
        }
        $order = $this->order(100.0);
        $logger->markActed($this->customerId, $order);

        foreach ([$first => 3, $second => 1] as $campaignId => $sent) {
            $expected = ['sent' => $sent, 'converted' => 1, 'revenue' => 100.0];
            self::assertSame($expected, $this->pick($logger->getStats($campaignId)[0]));
            self::assertSame($expected, $this->pick($logger->getStatsForWindow($from, $to)[$campaignId]));
        }
        foreach ([$logger->getOrderTotals(), $logger->getOrderTotalsForWindow($from, $to)] as $index => $totals) {
            self::assertSame($before[$index]['orders'] + 1, $totals['orders']);
            self::assertEqualsWithDelta($before[$index]['revenue'] + 100.0, $totals['revenue'], 0.001);
        }

        $this->cancel($order);

        self::assertSame(
            ['sent' => 3, 'converted' => 0, 'revenue' => 0.0],
            $this->pick($logger->getStats($first)[0])
        );
        self::assertSame($before[0]['orders'], $logger->getOrderTotals()['orders']);
    }

    public function testAnOrderAfterTwoRemindersOfOneKindIsRecoveredOnce(): void
    {
        $logger = self::$objectManager->get(TriggerOutcomeLogger::class);
        $before = $logger->getStats()[TriggerOutcomeLogger::TRIGGER_WIN_BACK];
        foreach (['-2 days', '-1 day'] as $when) {
            $this->insert('ordo_trigger_outcome_log', [
                'trigger_type' => TriggerOutcomeLogger::TRIGGER_WIN_BACK,
                'customer_id' => $this->customerId,
                'sent_at' => $this->at($when),
            ]);
        }
        $order = $this->order(100.0);
        $logger->markActed($this->customerId, $order);

        $after = $logger->getStats()[TriggerOutcomeLogger::TRIGGER_WIN_BACK];
        self::assertSame($before['responded'] + 1, $after['responded']);
        self::assertEqualsWithDelta($before['recovered_revenue'] + 100.0, $after['recovered_revenue'], 0.001);

        $this->cancel($order);

        self::assertSame($before['responded'], $logger->getStats()[TriggerOutcomeLogger::TRIGGER_WIN_BACK]['responded']);
    }

    /**
     * @param array{sent: int, converted: int, revenue: float} $row
     * @return array{sent: int, converted: int, revenue: float}
     */
    private function pick(array $row): array
    {
        return ['sent' => $row['sent'], 'converted' => $row['converted'], 'revenue' => $row['revenue']];
    }

    private function order(float $total): int
    {
        return $this->insert('sales_order', [
            'customer_id' => $this->customerId,
            'state' => 'new',
            'base_grand_total' => $total,
            'created_at' => $this->at('-1 hour'),
        ]);
    }

    private function cancel(int $orderId): void
    {
        $this->connection->update(
            $this->resource->getTableName('sales_order'),
            ['state' => 'canceled'],
            ['entity_id = ?' => $orderId]
        );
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
