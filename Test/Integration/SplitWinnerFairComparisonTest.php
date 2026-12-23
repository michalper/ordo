<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\ObjectManagerInterface;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\Campaign\SplitWinnerCalculator;
use Ordo\Automation\Model\CampaignActionFactory;
use Ordo\Automation\Model\Config\Source\AbTestDecisionMetric;
use Ordo\Automation\Model\ResourceModel\Campaign\Action as CampaignActionResource;
use PHPUnit\Framework\TestCase;

/**
 * What the automatic A/B winner is decided from, on real rows: messages that went out since the
 * test started, compared per message sent, each order counted once. Everything is rolled back.
 *
 * Run from the Magento root: vendor/bin/phpunit --bootstrap app/bootstrap.php
 * vendor/michalper/ordo/Test/Integration/SplitWinnerFairComparisonTest.php
 */
class SplitWinnerFairComparisonTest extends TestCase
{
    private static ObjectManagerInterface $objectManager;

    private ResourceConnection $resource;
    private AdapterInterface $connection;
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
        // Only this test's split action is decided.
        $this->connection->update(
            $this->resource->getTableName('ordo_campaign_action'),
            ['type' => 'split_off'],
            ['type = ?' => 'split']
        );
        $this->campaignId = $this->insert('ordo_campaign', ['name' => 'Split by revenue test']);
    }

    protected function tearDown(): void
    {
        $this->connection->rollBack();
    }

    public function testTheVariantThatEarnsMorePerMessageWins(): void
    {
        $this->splitAction(['test_started_at' => $this->at('-1 day')]);
        // Before the test started: would make "a" the winner by far.
        $this->sends('a', 10, '-2 days', $this->order(100000));
        // a: 100 for 40 sends. b: 60 for 10 sends, and one order credited to two of them.
        $this->sends('a', 39, '-1 hour');
        $this->sends('a', 1, '-1 hour', $this->order(100));
        $this->sends('b', 8, '-1 hour');
        $this->sends('b', 2, '-1 hour', $this->order(60));

        self::assertSame('b', $this->decideBy(AbTestDecisionMetric::REVENUE));
    }

    public function testAnOrderCreditedToSeveralSendsCountsOnce(): void
    {
        $this->splitAction(['test_started_at' => $this->at('-1 day')]);
        $this->sends('a', 9, '-1 hour');
        $this->sends('a', 1, '-1 hour', $this->order(100));
        $this->sends('b', 7, '-1 hour');
        $this->sends('b', 3, '-1 hour', $this->order(60));

        self::assertSame('a', $this->decideBy(AbTestDecisionMetric::REVENUE));
    }

    /**
     * New variants start a new test: the sends of the previous one must not decide it.
     */
    public function testClicksOfThePreviousTestDoNotDecideTheNewOne(): void
    {
        $actionId = $this->splitAction([]);
        $this->messages('a', 'sent', 10, 10, '-1 hour');
        $this->messages('b', 'sent', 10, 0, '-1 hour');
        $resource = self::$objectManager->get(CampaignActionResource::class);
        $action = self::$objectManager->get(CampaignActionFactory::class)->create();
        $resource->load($action, $actionId);
        $newActions = [['type' => 'send_email', 'params' => ['message' => 'new']]];
        $action->setParamsJson((string) json_encode(['variants' => [
            ['key' => 'a', 'weight' => 50, 'actions' => $newActions],
            ['key' => 'b', 'weight' => 50, 'actions' => $newActions],
        ]]));
        $resource->save($action);

        self::assertNull($this->decideBy(AbTestDecisionMetric::CTR));

        $this->messages('a', 'sent', 10, 0, '+1 minute');
        $this->messages('b', 'sent', 10, 5, '+1 minute');
        self::assertSame('b', $this->decideBy(AbTestDecisionMetric::CTR));
    }

    public function testSavingTheSameVariantsAgainKeepsTheTestRunning(): void
    {
        $actionId = $this->splitAction(['test_started_at' => $this->at('-1 day')]);
        $this->messages('a', 'sent', 10, 0, '-1 hour');
        $this->messages('b', 'sent', 10, 5, '-1 hour');
        $resource = self::$objectManager->get(CampaignActionResource::class);
        $action = self::$objectManager->get(CampaignActionFactory::class)->create();
        $resource->load($action, $actionId);
        // The flow editor posts only the variants.
        $action->setParamsJson((string) json_encode(['variants' => $action->getParams()['variants']]));
        $resource->save($action);

        self::assertSame('b', $this->decideBy(AbTestDecisionMetric::CTR));
    }

    public function testMessagesThatNeverWentOutDoNotCount(): void
    {
        $this->splitAction([]);
        $this->messages('a', 'sent', 10, 4, '-1 hour');
        $this->messages('b', 'delivered', 9, 5, '-1 hour');
        foreach (['failed', 'suppressed', 'opted_out'] as $status) {
            $this->messages('b', $status, 5, 0, '-1 hour');
        }
        self::assertNull($this->decideBy(AbTestDecisionMetric::CTR), 'b has 9 sent messages, not 24');

        $this->messages('b', 'sent', 1, 0, '-1 hour');
        self::assertSame('b', $this->decideBy(AbTestDecisionMetric::CTR), '5 of 10 beats 4 of 10');
    }

    /**
     * Leaving over a message doesn't undo it: b must not look better because people unsubscribed.
     */
    public function testAMessageThatMadeTheCustomerUnsubscribeStillCounts(): void
    {
        $this->splitAction([]);
        $this->messages('a', 'sent', 10, 6, '-1 hour');
        $this->messages('b', 'sent', 10, 7, '-1 hour');
        for ($i = 0; $i < 5; $i++) {
            $this->insert('ordo_message_log', [
                'channel' => 'email',
                'to_address' => 'split-winner@example.com',
                'status' => 'opted_out',
                'provider_message_id' => uniqid('split-winner-', true),
                'campaign_id' => $this->campaignId,
                'variant' => 'b',
                'sent_at' => $this->at('-1 hour'),
            ]);
        }

        self::assertSame('a', $this->decideBy(AbTestDecisionMetric::CTR), '6 of 10 beats 7 of 15');
    }

    public function testACanceledOrderDoesNotCount(): void
    {
        $this->splitAction(['test_started_at' => $this->at('-1 day')]);
        $this->sends('a', 9, '-1 hour');
        $this->sends('a', 1, '-1 hour', $this->order(100, 'canceled'));
        $this->sends('b', 9, '-1 hour');
        $this->sends('b', 1, '-1 hour', $this->order(10, 'complete'));

        self::assertSame('b', $this->decideBy(AbTestDecisionMetric::REVENUE));
    }

    private function messages(string $variant, string $status, int $count, int $clicked, string $when): void
    {
        for ($i = 0; $i < $count; $i++) {
            $messageId = $this->insert('ordo_message_log', [
                'channel' => 'email',
                'to_address' => 'split-winner@example.com',
                'status' => $status,
                'campaign_id' => $this->campaignId,
                'variant' => $variant,
                'sent_at' => $this->at($when),
            ]);
            if ($i < $clicked) {
                $this->insert('ordo_message_log_event', ['message_log_id' => $messageId, 'event_type' => 'clicked']);
            }
        }
    }

    private function decideBy(string $metric): ?string
    {
        $config = $this->createStub(Config::class);
        $config->method('isAbTestAutoWinnerEnabled')->willReturn(true);
        $config->method('getAbTestMinSampleSize')->willReturn(10);
        $config->method('getAbTestDecisionMetric')->willReturn($metric);
        self::$objectManager->create(SplitWinnerCalculator::class, ['config' => $config])->decideWinners();

        $params = json_decode((string) $this->connection->fetchOne(
            $this->connection->select()
                ->from($this->resource->getTableName('ordo_campaign_action'), ['params'])
                ->where('campaign_id = ?', $this->campaignId)
        ), true);

        return $params['winner'] ?? null;
    }

    /**
     * @param array<string, mixed> $extraParams
     */
    private function splitAction(array $extraParams): int
    {
        return $this->insert('ordo_campaign_action', [
            'campaign_id' => $this->campaignId,
            'type' => 'split',
            'params' => json_encode($extraParams + ['variants' => [
                ['key' => 'a', 'weight' => 80, 'actions' => []],
                ['key' => 'b', 'weight' => 20, 'actions' => []],
            ]]),
        ]);
    }

    private function sends(string $variant, int $count, string $when, ?int $orderId = null): void
    {
        for ($i = 0; $i < $count; $i++) {
            $this->insert('ordo_campaign_outcome_log', [
                'campaign_id' => $this->campaignId,
                'variant' => $variant,
                'customer_id' => 1,
                'sent_at' => $this->at($when),
                'acted_at' => $orderId !== null ? $this->at($when) : null,
                'order_id' => $orderId,
            ]);
        }
    }

    private function order(float $total, ?string $state = null): int
    {
        return $this->insert('sales_order', ['base_grand_total' => $total, 'state' => $state]);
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
