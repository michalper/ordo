<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Ordo\Automation\Model\CampaignOutcomeLogger;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

class CampaignOutcomeLoggerTest extends TestCase
{
    private function makeSelect(): Select
    {
        $select = $this->createStub(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('joinLeft')->willReturnSelf();
        $select->method('distinct')->willReturnSelf();
        $select->method('joinInner')->willReturnSelf();
        $select->method('group')->willReturnSelf();
        $select->method('where')->willReturnSelf();
        $select->method('order')->willReturnSelf();
        $select->method('limit')->willReturnSelf();

        return $select;
    }

    public function testLogSentInsertsRow(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects(self::once())->method('insert')->with(
            'ordo_campaign_outcome_log',
            self::callback(function (array $data): bool {
                return $data['campaign_id'] === 5
                    && $data['variant'] === 'b'
                    && $data['customer_id'] === 42
                    && isset($data['sent_at'])
                    && array_key_exists('trigger_order_id', $data)
                    && $data['trigger_order_id'] === null;
            })
        );
        $connection->expects(self::never())->method('fetchRow');
        $connection->expects(self::never())->method('update');

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $logger = new CampaignOutcomeLogger($resourceConnection);
        $logger->logSent(5, 'b', 42);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testLogSentPersistsTriggerOrderIdOnTheInsertedRow(): void
    {
        $select = $this->createMock(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('order')->willReturnSelf();
        $select->method('limit')->willReturnSelf();
        $select->method('where')->willReturnSelf();

        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->method('fetchRow')->willReturn(false);
        $connection->expects(self::once())->method('insert')->with(
            'ordo_campaign_outcome_log',
            self::callback(fn (array $data): bool => $data['trigger_order_id'] === 100)
        );
        $connection->expects(self::never())->method('update');

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $logger = new CampaignOutcomeLogger($resourceConnection);
        $logger->logSent(5, null, 42, 100);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testLogSentWithTriggerOrderIdMarksAnAlreadyExistingLaterOrderAsConverted(): void
    {
        $select = $this->createMock(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('order')->willReturnSelf();
        $select->method('limit')->willReturnSelf();
        $seenWhereConditions = [];
        $select->method('where')->willReturnCallback(
            function (string $condition, mixed $value = null) use ($select, &$seenWhereConditions) {
                $seenWhereConditions[$condition] = $value;
                return $select;
            }
        );

        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->expects(self::once())->method('insert');
        $connection->expects(self::once())->method('fetchRow')->willReturn(['entity_id' => '555']);
        $connection->expects(self::once())->method('update')->with(
            'ordo_campaign_outcome_log',
            self::callback(fn (array $data): bool => $data['order_id'] === 555 && isset($data['acted_at'])),
            self::callback(fn (array $where): bool => $where['customer_id = ?'] === 42)
        );

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $logger = new CampaignOutcomeLogger($resourceConnection);
        // triggerOrderId=100 is the order whose own dispatch produced this send - a DIFFERENT,
        // already-existing, LATER order #555 for the same customer is what gets credited.
        $logger->logSent(5, null, 42, 100);

        self::assertSame(42, $seenWhereConditions['customer_id = ?'] ?? null);
        self::assertSame(100, $seenWhereConditions['entity_id > ?'] ?? null);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testLogSentWithTriggerOrderIdDoesNothingWhenNoLaterOrderExistsYet(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->method('fetchRow')->willReturn(false);
        $connection->expects(self::never())->method('update');

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $logger = new CampaignOutcomeLogger($resourceConnection);
        $logger->logSent(5, null, 42, 100);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testLogSentWithTriggerOrderIdDoesNotCreditAnOlderOrder(): void
    {
        // The exact bug this method must never reintroduce: a plain "entity_id != $triggerOrderId"
        // exclusion would match the customer's OWN FIRST, already-attributed order when this same
        // campaign re-dispatches for their SECOND order - entity_id > $triggerOrderId is what
        // actually enforces "later order only".
        $select = $this->createMock(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('order')->willReturnSelf();
        $select->method('limit')->willReturnSelf();
        $seenWhereConditions = [];
        $select->expects(self::exactly(2))->method('where')->willReturnCallback(
            function (string $condition, mixed $value = null) use ($select, &$seenWhereConditions) {
                $seenWhereConditions[$condition] = $value;
                return $select;
            }
        );

        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        // No order with entity_id > 200 exists yet (order #100 is older, order #200 is itself) -
        // fetchRow correctly returns nothing, so no update happens.
        $connection->method('fetchRow')->willReturn(false);
        $connection->expects(self::never())->method('update');

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $logger = new CampaignOutcomeLogger($resourceConnection);
        $logger->logSent(5, null, 42, 200);

        self::assertSame(42, $seenWhereConditions['customer_id = ?'] ?? null);
        self::assertSame(200, $seenWhereConditions['entity_id > ?'] ?? null);
    }

    public function testMarkActedUpdatesMostRecentUnactedRow(): void
    {
        $placedAt = $this->createMock(Select::class);
        $placedAt->expects(self::once())->method('from')->with('sales_order', ['created_at'])->willReturnSelf();
        $placedAt->expects(self::once())->method('where')->with('entity_id = ?', 99)->willReturnSelf();
        $placedAt->method('__toString')->willReturn('PLACED_AT');
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($placedAt);
        $connection->expects(self::once())->method('update')->with(
            'ordo_campaign_outcome_log',
            self::callback(fn (array $data): bool => $data['order_id'] === 99 && isset($data['acted_at'])),
            self::callback(function (array $where): bool {
                return $where['customer_id = ?'] === 42
                    && in_array('acted_at IS NULL', $where, true)
                    && array_key_exists('sent_at >= ?', $where)
                    && in_array('(sent_at <= (PLACED_AT) OR trigger_order_id < 99)', $where, true);
            })
        );

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $logger = new CampaignOutcomeLogger($resourceConnection);
        $logger->markActed(42, 99);
    }

    public function testMarkActedExcludesARowTriggeredByTheSameOrderItWouldCredit(): void
    {
        // The exact bug a real CI run caught: a campaign still enabled for order_placed sends
        // again on every order, so a customer's own current order can race its own (queue-
        // consumed) dispatch - if that dispatch's logSent() lands first, the fresh row it just
        // wrote must never be credited to the very order that caused it.
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->expects(self::once())->method('update')->with(
            'ordo_campaign_outcome_log',
            self::anything(),
            self::callback(function (array $where): bool {
                return array_key_exists('(trigger_order_id IS NULL OR trigger_order_id <> ?)', $where)
                    && $where['(trigger_order_id IS NULL OR trigger_order_id <> ?)'] === 99;
            })
        );

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $logger = new CampaignOutcomeLogger($resourceConnection);
        $logger->markActed(42, 99);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetStatsComputesConversionRatePerVariant(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->method('fetchAll')->willReturnOnConsecutiveCalls([
            [
                'campaign_id' => '5',
                'variant' => 'a',
                'sent' => '4',
            ],
            [
                'campaign_id' => '5',
                'variant' => 'b',
                'sent' => '0',
            ],
        ], [['campaign_id' => '5', 'variant' => 'a', 'orders' => '1', 'revenue' => '149.990000']], []);

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $logger = new CampaignOutcomeLogger($resourceConnection);
        $stats = $logger->getStats();

        self::assertSame(
            [
                'campaign_id' => 5,
                'variant' => 'a',
                'sent' => 4,
                'converted' => 1,
                'conversion_rate' => 25.0,
                'revenue' => 149.99,
            ],
            $stats[0]
        );
        self::assertSame(
            [
                'campaign_id' => 5,
                'variant' => 'b',
                'sent' => 0,
                'converted' => 0,
                'conversion_rate' => 0.0,
                'revenue' => 0.0,
            ],
            $stats[1]
        );
    }

    /**
     * Pruned sends (docs/adr/0137) add to "sent" of their campaign and variant - also for a
     * campaign/variant whose sends were all pruned - and never to "converted".
     */
    public function testGetStatsAddsPrunedSendsFromTheRollup(): void
    {
        $rollupConditions = [];
        $rollupSelect = $this->createStub(Select::class);
        $rollupSelect->method('from')->willReturnSelf();
        $rollupSelect->method('where')->willReturnCallback(
            function (string $cond, $value) use (&$rollupConditions, $rollupSelect) {
                $rollupConditions[] = [$cond, $value];

                return $rollupSelect;
            }
        );

        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturnOnConsecutiveCalls(
            $this->makeSelect(),
            $this->makeSelect(),
            $this->makeSelect(),
            $rollupSelect
        );
        $connection->method('fetchAll')->willReturnOnConsecutiveCalls(
            [['campaign_id' => '5', 'variant' => 'a', 'sent' => '4']],
            [['campaign_id' => '5', 'variant' => 'a', 'orders' => '1', 'revenue' => '100']],
            [
                ['campaign_id' => '5', 'variant' => 'a', 'sent' => '6'],
                ['campaign_id' => '9', 'variant' => '', 'sent' => '3'],
            ]
        );

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        self::assertSame(
            [
                [
                    'campaign_id' => 5,
                    'variant' => 'a',
                    'sent' => 10,
                    'converted' => 1,
                    'conversion_rate' => 10.0,
                    'revenue' => 100.0,
                ],
                [
                    'campaign_id' => 9,
                    'variant' => null,
                    'sent' => 3,
                    'converted' => 0,
                    'conversion_rate' => 0.0,
                    'revenue' => 0.0,
                ],
            ],
            (new CampaignOutcomeLogger($resourceConnection))->getStats()
        );
        self::assertSame([['is_holdout = ?', 0]], $rollupConditions);
    }

    public function testGetHoldoutStatsAddsPrunedHoldoutRowsFromTheRollup(): void
    {
        $rollupConditions = [];
        $rollupFrom = [];
        $rollupSelect = $this->createStub(Select::class);
        $rollupSelect->method('from')->willReturnCallback(
            function ($name, $cols) use (&$rollupFrom, $rollupSelect) {
                $rollupFrom = [$name, $cols];

                return $rollupSelect;
            }
        );
        $rollupSelect->method('where')->willReturnCallback(
            function (string $cond, $value) use (&$rollupConditions, $rollupSelect) {
                $rollupConditions[] = [$cond, $value];

                return $rollupSelect;
            }
        );
        $select = $this->createStub(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('group')->willReturnSelf();
        $select->method('distinct')->willReturnSelf();
        $select->method('where')->willReturnSelf();

        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturnOnConsecutiveCalls(
            $select,
            $this->makeSelect(),
            $this->makeSelect(),
            $rollupSelect
        );
        $connection->method('fetchAll')->willReturnOnConsecutiveCalls(
            [['campaign_id' => '5', 'holdout_count' => '20']],
            [['campaign_id' => '5', 'orders' => '2', 'revenue' => '50']],
            [
                ['campaign_id' => '5', 'variant' => '', 'sent' => '20'],
                ['campaign_id' => '8', 'variant' => '', 'sent' => '4'],
            ]
        );

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        self::assertSame(
            [
                5 => [
                    'campaign_id' => 5,
                    'holdout_count' => 40,
                    'holdout_converted' => 2,
                    'holdout_conversion_rate' => 5.0,
                ],
                8 => [
                    'campaign_id' => 8,
                    'holdout_count' => 4,
                    'holdout_converted' => 0,
                    'holdout_conversion_rate' => 0.0,
                ],
            ],
            (new CampaignOutcomeLogger($resourceConnection))->getHoldoutStats()
        );
        self::assertSame(['ordo_campaign_outcome_rollup', ['campaign_id', 'variant', 'sent']], $rollupFrom);
        self::assertSame([['is_holdout = ?', 1]], $rollupConditions);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetStatsWithCampaignIdFiltersTheQuery(): void
    {
        $select = $this->createMock(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('joinLeft')->willReturnSelf();
        $select->method('distinct')->willReturnSelf();
        $select->method('joinInner')->willReturnSelf();
        $select->method('group')->willReturnSelf();
        $seenWhereConditions = [];
        $select->method('where')->willReturnCallback(
            function (string $condition, mixed $value = null) use ($select, &$seenWhereConditions) {
                $seenWhereConditions[$condition] = $value;
                return $select;
            }
        );

        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->method('fetchAll')->willReturn([]);

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $logger = new CampaignOutcomeLogger($resourceConnection);
        self::assertSame([], $logger->getStats(5));

        self::assertSame(5, $seenWhereConditions['o.campaign_id = ?'] ?? null);
        // the rollup of pruned sends is read for the same campaign only
        self::assertSame(5, $seenWhereConditions['campaign_id = ?'] ?? null);
    }

    /**
     * The exact "never let a held-out customer count as sent" bug this feature must not
     * introduce - getStats() has to filter is_holdout, unconditionally, not only when a
     * $campaignId is also given.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testGetStatsAlwaysExcludesHoldoutRows(): void
    {
        $select = $this->createMock(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('joinLeft')->willReturnSelf();
        $select->method('distinct')->willReturnSelf();
        $select->method('joinInner')->willReturnSelf();
        $select->method('group')->willReturnSelf();
        $seenWhereConditions = [];
        $select->method('where')->willReturnCallback(
            function (string $condition, mixed $value = null) use ($select, &$seenWhereConditions) {
                $seenWhereConditions[$condition] = $value;
                return $select;
            }
        );

        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->method('fetchAll')->willReturn([]);

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $logger = new CampaignOutcomeLogger($resourceConnection);
        $logger->getStats();

        self::assertSame(0, $seenWhereConditions['o.is_holdout = ?'] ?? null);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetStatsForWindowComputesConversionRateKeyedByCampaignId(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->method('fetchAll')->willReturnOnConsecutiveCalls(
            [['campaign_id' => '5', 'sent' => '20'], ['campaign_id' => '7', 'sent' => '0']],
            [['campaign_id' => '5', 'orders' => '4', 'revenue' => '199.990000']]
        );

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $logger = new CampaignOutcomeLogger($resourceConnection);
        $stats = $logger->getStatsForWindow(new \DateTimeImmutable('2026-01-01'), new \DateTimeImmutable('2026-01-08'));

        self::assertSame(
            [
                'campaign_id' => 5,
                'sent' => 20,
                'converted' => 4,
                'conversion_rate' => 20.0,
                'revenue' => 199.99,
            ],
            $stats[5]
        );
        self::assertSame(
            [
                'campaign_id' => 7,
                'sent' => 0,
                'converted' => 0,
                'conversion_rate' => 0.0,
                'revenue' => 0.0,
            ],
            $stats[7]
        );
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetStatsForWindowBoundsBySentAt(): void
    {
        $select = $this->createMock(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('joinLeft')->willReturnSelf();
        $select->method('distinct')->willReturnSelf();
        $select->method('joinInner')->willReturnSelf();
        $select->method('group')->willReturnSelf();
        $seenWhereConditions = [];
        $select->method('where')->willReturnCallback(
            function (string $condition, mixed $value = null) use ($select, &$seenWhereConditions) {
                $seenWhereConditions[$condition] = $value;
                return $select;
            }
        );

        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->method('fetchAll')->willReturn([]);

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $logger = new CampaignOutcomeLogger($resourceConnection);
        $logger->getStatsForWindow(new \DateTimeImmutable('2026-01-01 00:00:00'), new \DateTimeImmutable('2026-01-08 00:00:00'));

        // The orders are counted for the same sends.
        self::assertSame('2026-01-01 00:00:00', $seenWhereConditions['sent_at >= ?'] ?? null);
        self::assertSame('2026-01-08 00:00:00', $seenWhereConditions['sent_at < ?'] ?? null);
        self::assertSame(0, $seenWhereConditions['is_holdout = ?'] ?? null);
        self::assertSame('2026-01-01 00:00:00', $seenWhereConditions['o.sent_at >= ?'] ?? null);
        self::assertSame('2026-01-08 00:00:00', $seenWhereConditions['o.sent_at < ?'] ?? null);
        self::assertSame(0, $seenWhereConditions['o.is_holdout = ?'] ?? null);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testLogHeldOutInsertsRowWithIsHoldoutTrueAndNoVariant(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects(self::once())->method('insert')->with(
            'ordo_campaign_outcome_log',
            self::callback(function (array $data): bool {
                return $data['campaign_id'] === 5
                    && $data['variant'] === null
                    && $data['customer_id'] === 42
                    && $data['is_holdout'] === true
                    && array_key_exists('trigger_order_id', $data)
                    && $data['trigger_order_id'] === null;
            })
        );
        $connection->expects(self::never())->method('fetchRow');
        $connection->expects(self::never())->method('update');

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $logger = new CampaignOutcomeLogger($resourceConnection);
        $logger->logHeldOut(5, 42);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testLogSentInsertsRowWithIsHoldoutFalse(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects(self::once())->method('insert')->with(
            'ordo_campaign_outcome_log',
            self::callback(fn (array $data): bool => $data['is_holdout'] === false)
        );

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $logger = new CampaignOutcomeLogger($resourceConnection);
        $logger->logSent(5, 'b', 42);
    }

    /**
     * Same race-protection catch-up logSent() already has (markActed() on an already-existing
     * later order) must also apply to a held-out customer's row - their own organic conversion
     * still has to be captured even if the catch-up query happens to run before their own next
     * order's sales_order_save_after observer does.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testLogHeldOutWithTriggerOrderIdMarksAnAlreadyExistingLaterOrderAsConverted(): void
    {
        $select = $this->createMock(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('order')->willReturnSelf();
        $select->method('limit')->willReturnSelf();
        $select->method('where')->willReturnSelf();

        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->expects(self::once())->method('insert');
        $connection->expects(self::once())->method('fetchRow')->willReturn(['entity_id' => '555']);
        $connection->expects(self::once())->method('update')->with(
            'ordo_campaign_outcome_log',
            self::callback(fn (array $data): bool => $data['order_id'] === 555 && isset($data['acted_at'])),
            self::anything()
        );

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $logger = new CampaignOutcomeLogger($resourceConnection);
        $logger->logHeldOut(5, 42, 100);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetHoldoutStatsComputesConversionRatePerCampaign(): void
    {
        $select = $this->createMock(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('group')->willReturnSelf();
        $select->method('distinct')->willReturnSelf();
        $select->method('joinInner')->willReturnSelf();
        $select->method('where')->willReturnSelf();

        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->method('fetchAll')->willReturnOnConsecutiveCalls(
            [['campaign_id' => '5', 'holdout_count' => '20'], ['campaign_id' => '7', 'holdout_count' => '0']],
            [['campaign_id' => '5', 'orders' => '2', 'revenue' => '50']],
            []
        );

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $logger = new CampaignOutcomeLogger($resourceConnection);
        $stats = $logger->getHoldoutStats();

        self::assertSame(
            [
                'campaign_id' => 5,
                'holdout_count' => 20,
                'holdout_converted' => 2,
                'holdout_conversion_rate' => 10.0,
            ],
            $stats[5]
        );
        self::assertSame(
            [
                'campaign_id' => 7,
                'holdout_count' => 0,
                'holdout_converted' => 0,
                'holdout_conversion_rate' => 0.0,
            ],
            $stats[7]
        );
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetHoldoutStatsFiltersToHoldoutRowsOnly(): void
    {
        $select = $this->createMock(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('group')->willReturnSelf();
        $select->method('distinct')->willReturnSelf();
        $select->method('joinInner')->willReturnSelf();
        $seenWhereConditions = [];
        $select->method('where')->willReturnCallback(
            function (string $condition, mixed $value = null) use ($select, &$seenWhereConditions) {
                $seenWhereConditions[$condition] = $value;
                return $select;
            }
        );

        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->method('fetchAll')->willReturn([]);

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $logger = new CampaignOutcomeLogger($resourceConnection);
        $logger->getHoldoutStats(5);

        self::assertSame(1, $seenWhereConditions['o.is_holdout = ?'] ?? null);
        self::assertSame(5, $seenWhereConditions['o.campaign_id = ?'] ?? null);
    }

    public function testOrderTotalsAreReadOnceForAllCampaigns(): void
    {
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->method('fetchAll')->willReturnOnConsecutiveCalls(
            [['orders' => '3', 'revenue' => '250.5']],
            [],
            [['orders' => '1', 'revenue' => '100']],
            []
        );
        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnArgument(0);

        $logger = new CampaignOutcomeLogger($resourceConnection);
        $from = new \DateTimeImmutable('2026-01-01');
        $to = new \DateTimeImmutable('2026-01-08');

        self::assertSame(['orders' => 3, 'revenue' => 250.5], $logger->getOrderTotals());
        self::assertSame(['orders' => 0, 'revenue' => 0.0], $logger->getOrderTotals());
        self::assertSame(['orders' => 1, 'revenue' => 100.0], $logger->getOrderTotalsForWindow($from, $to));
        self::assertSame(['orders' => 0, 'revenue' => 0.0], $logger->getOrderTotalsForWindow($from, $to));
    }
}
