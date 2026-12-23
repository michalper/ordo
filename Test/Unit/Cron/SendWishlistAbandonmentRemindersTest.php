<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Cron;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Ordo\Automation\Api\Data\CampaignTriggerInterface;
use Ordo\Automation\Cron\SendWishlistAbandonmentReminders;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\CampaignDispatcher;
use Ordo\Automation\Model\Cron\CustomerStoreFilter;
use Ordo\Automation\Model\Cron\ReminderLogStore;
use Ordo\Automation\Model\Cron\RunTimeBudget;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class SendWishlistAbandonmentRemindersTest extends TestCase
{
    use MakesCronRunLoggerTrait;
    use MakesStoreSettingGroupsTrait;

    private function makeSelect(): Select
    {
        $select = $this->createStub(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('joinInner')->willReturnSelf();
        $select->method('joinLeft')->willReturnSelf();
        $select->method('where')->willReturnSelf();
        $select->method('group')->willReturnSelf();
        $select->method('having')->willReturnSelf();
        $select->method('order')->willReturnSelf();

        return $select;
    }

    private function makeConnection(
        array $rows,
        int $concurrentClaimCount = 0,
        ?Select $select = null
    ): AdapterInterface
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($select ?? $this->makeSelect());
        $connection->method('quoteIdentifier')->willReturnCallback(fn (string $s) => "`{$s}`");
        $connection->method('quote')->willReturnCallback(fn ($value) => "'{$value}'");
        $connection->method('quoteInto')->willReturnCallback(
            fn (string $text, $value) => str_replace('?', "'{$value}'", $text)
        );
        $connection->method('fetchAll')->willReturn($rows);
        // ReminderLogStore::claim(): the GET_LOCK acquisition succeeds, and its re-check counts
        // $concurrentClaimCount log rows written since this run started (0 = free to claim).
        $connection->method('fetchOne')->willReturnCallback(
            fn ($query) => is_string($query) && str_contains($query, 'GET_LOCK') ? 1 : $concurrentClaimCount
        );

        return $connection;
    }

    private function makeResourceConnection(AdapterInterface $connection): ResourceConnection
    {
        $resourceConnection = $this->createMock(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        return $resourceConnection;
    }

    public function testExecuteSkipsWhenDisabled(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isWishlistAbandonmentEnabled')->willReturn(false);

        $resourceConnection = $this->createMock(ResourceConnection::class);
        $resourceConnection->expects(self::never())->method('getConnection');

        $this->makeCron($config, $resourceConnection)->execute();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteDispatchesCampaignForWishlistedProduct(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isWishlistAbandonmentEnabled')->willReturn(true);
        $config->method('getWishlistAbandonmentDelayDays')->willReturn(7);
        $config->method('getWishlistAbandonmentMaxReminders')->willReturn(1);

        $connection = $this->makeConnection([
            ['customer_id' => 5, 'event_key' => 'SKU-1', 'reminders_sent' => 0],
        ]);
        $connection->expects(self::once())->method('insert');

        $resourceConnection = $this->makeResourceConnection($connection);

        $dispatcher = $this->createMock(CampaignDispatcher::class);
        $dispatcher->expects(self::once())->method('dispatch')->with(
            CampaignTriggerInterface::TRIGGER_WISHLIST_ABANDONED,
            [
                'customer_id' => 5,
                'product_sku' => 'SKU-1',
            ]
        );

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')
            ->with(self::stringContains('1 wishlist abandonment triggers'));

        $this->makeCron($config, $resourceConnection, $dispatcher, $logger)->execute();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteLogsErrorAndRollsBackClaimWhenDispatchThrows(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isWishlistAbandonmentEnabled')->willReturn(true);
        $config->method('getWishlistAbandonmentDelayDays')->willReturn(7);
        $config->method('getWishlistAbandonmentMaxReminders')->willReturn(1);

        $connection = $this->makeConnection([
            ['customer_id' => 5, 'event_key' => 'SKU-1', 'reminders_sent' => 0],
        ]);
        $connection->expects(self::once())->method('insert');
        $connection->expects(self::once())->method('delete');

        $resourceConnection = $this->makeResourceConnection($connection);

        $dispatcher = $this->createMock(CampaignDispatcher::class);
        $dispatcher->method('dispatch')->willThrowException(new \RuntimeException('dispatch failed'));

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error');

        $this->makeCron($config, $resourceConnection, $dispatcher, $logger)->execute();
    }

    /**
     * Regression: a plain insert-then-dispatch let two overlapping runs (both counting the same
     * reminders_sent before either logged) dispatch the same customer/sku twice - the claim's
     * atomic re-check for a log row written since this run started must make the loser skip.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteDoesNotDispatchWhenAConcurrentRunAlreadyClaimedTheRow(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isWishlistAbandonmentEnabled')->willReturn(true);
        $config->method('getWishlistAbandonmentDelayDays')->willReturn(7);
        $config->method('getWishlistAbandonmentMaxReminders')->willReturn(1);

        $connection = $this->makeConnection(
            [['customer_id' => 5, 'event_key' => 'SKU-1', 'reminders_sent' => 0]],
            concurrentClaimCount: 1
        );
        $connection->expects(self::never())->method('insert');

        $resourceConnection = $this->makeResourceConnection($connection);

        $dispatcher = $this->createMock(CampaignDispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')
            ->with(self::stringContains('0 wishlist abandonment triggers'));

        $this->makeCron($config, $resourceConnection, $dispatcher, $logger)->execute();
    }

    /**
     * Items added longer ago than the max age (counted on top of the delay) are left out; 0 means
     * no limit.
     *
     * @return array<string, array{int, string|null}>
     */
    public static function maxAgeProvider(): array
    {
        return [
            'default 30 days' => [30, '-37 days'],
            'custom 90 days' => [90, '-97 days'],
            'no limit' => [0, null],
        ];
    }

    #[DataProvider('maxAgeProvider')]
    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteSkipsItemsOlderThanTheMaxAge(int $maxAgeDays, ?string $expectedOffset): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isWishlistAbandonmentEnabled')->willReturn(true);
        $config->method('getWishlistAbandonmentDelayDays')->willReturn(7);
        $config->method('getWishlistAbandonmentMaxReminders')->willReturn(1);
        $config->method('getWishlistAbandonmentMaxAgeDays')->willReturn($maxAgeDays);

        $conditions = [];
        $select = $this->createStub(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('joinInner')->willReturnSelf();
        $select->method('joinLeft')->willReturnSelf();
        $select->method('where')->willReturnCallback(function (string $cond, $value = null) use (&$conditions, $select) {
            $conditions[$cond] = $value;

            return $select;
        });
        $select->method('group')->willReturnSelf();
        $select->method('having')->willReturnSelf();
        $select->method('order')->willReturnSelf();

        $before = time();
        $this->makeCron($config, $this->makeResourceConnection($this->makeConnection([], select: $select)))->execute();
        $after = time();

        self::assertArrayHasKey(
            'NOT EXISTS (SELECT 1 FROM `sales_order` AS o INNER JOIN `sales_order_item` AS oi ON oi.order_id = o.entity_id'
            . " WHERE o.customer_id = w.customer_id AND o.state != 'canceled'"
            . ' AND (oi.product_id = wi.product_id OR oi.sku = cpe.sku) AND o.created_at > wi.added_at)',
            $conditions
        );
        $oldest = (string) $conditions['wi.added_at >= ?'];
        if ($expectedOffset === null) {
            self::assertSame('1970-01-01 00:00:00', $oldest);

            return;
        }
        self::assertGreaterThanOrEqual((int) strtotime($expectedOffset, $before), (int) strtotime($oldest));
        self::assertLessThanOrEqual((int) strtotime($expectedOffset, $after), (int) strtotime($oldest));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteDispatchesNothingWhenNoRowsFound(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isWishlistAbandonmentEnabled')->willReturn(true);
        $config->method('getWishlistAbandonmentDelayDays')->willReturn(7);
        $config->method('getWishlistAbandonmentMaxReminders')->willReturn(1);

        $connection = $this->makeConnection([]);
        $connection->expects(self::never())->method('insert');

        $resourceConnection = $this->makeResourceConnection($connection);

        $dispatcher = $this->createMock(CampaignDispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')
            ->with(self::stringContains('0 wishlist abandonment triggers'));

        $this->makeCron($config, $resourceConnection, $dispatcher, $logger)->execute();
    }

    /**
     * A customer with several due items in one run gets one trigger, for the newest item (rows
     * come newest first); the other items are logged as handled without a trigger of their own.
     * A failed dispatch doesn't count - the customer's next item is still tried.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteDispatchesOneTriggerPerCustomerAndLogsTheRestAsHandled(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isWishlistAbandonmentEnabled')->willReturn(true);
        $config->method('getWishlistAbandonmentDelayDays')->willReturn(60);
        $config->method('getWishlistAbandonmentMaxReminders')->willReturn(1);

        $select = $this->createMock(Select::class);
        // The query's own columns, including the newest-item timestamp the per-customer pick
        // relies on. (The claim's re-check reuses this stub, so only the first call is the query.)
        $fromCalls = [];
        $select->method('from')->willReturnCallback(function ($name, $columns) use (&$fromCalls, $select) {
            $fromCalls[] = [$name, $columns];

            return $select;
        });
        $select->method('joinInner')->willReturnSelf();
        $select->method('joinLeft')->willReturnSelf();
        $select->method('where')->willReturnSelf();
        $select->method('group')->willReturnSelf();
        $select->method('having')->willReturnSelf();
        $select->expects(self::once())->method('order')->with('last_event_at DESC')->willReturnSelf();

        $connection = $this->makeConnection([
            ['customer_id' => 5, 'event_key' => 'SKU-NEWEST', 'reminders_sent' => 0, 'last_event_at' => '2026-12-18 10:00:00'],
            ['customer_id' => 7, 'event_key' => 'SKU-FAILS', 'reminders_sent' => 0, 'last_event_at' => '2026-12-18 09:30:00'],
            ['customer_id' => 5, 'event_key' => 'SKU-OLDER', 'reminders_sent' => 0, 'last_event_at' => '2026-12-18 09:00:00'],
            ['customer_id' => 7, 'event_key' => 'SKU-NEXT', 'reminders_sent' => 0, 'last_event_at' => '2026-12-18 08:00:00'],
        ], select: $select);
        $connection->expects(self::exactly(4))->method('insert');

        $resourceConnection = $this->makeResourceConnection($connection);

        $dispatched = [];
        $dispatcher = $this->createMock(CampaignDispatcher::class);
        $dispatcher->method('dispatch')->willReturnCallback(
            function (string $trigger, array $context) use (&$dispatched): void {
                self::assertSame('wishlist_abandoned', $trigger);
                if ($context['product_sku'] === 'SKU-FAILS') {
                    throw new \RuntimeException('dispatch failed');
                }
                $dispatched[] = $context['customer_id'] . ':' . $context['product_sku'];
            }
        );

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')
            ->with(self::stringContains('dispatched 2 wishlist abandonment triggers (1 more items covered'));

        $this->makeCron($config, $resourceConnection, $dispatcher, $logger)->execute();

        self::assertSame(['5:SKU-NEWEST', '7:SKU-NEXT'], $dispatched);
        self::assertSame(['wi' => 'wishlist_item'], $fromCalls[0][0]);
        self::assertSame(['last_event_at'], array_keys($fromCalls[0][1]));
        self::assertSame('MAX(wi.added_at)', (string) $fromCalls[0][1]['last_event_at']);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testEachStoreViewUsesItsOwnSettings(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isWishlistAbandonmentEnabled')->willReturnCallback(
            static fn (?int $storeId): bool => $storeId !== 1
        );
        $config->method('getWishlistAbandonmentDelayDays')->willReturnCallback(
            static fn (?int $storeId): int => $storeId === 2 ? 5 : 9
        );
        $config->method('getWishlistAbandonmentMaxReminders')->willReturnCallback(
            static fn (?int $storeId): int => $storeId === 2 ? 1 : 3
        );
        $config->method('getWishlistAbandonmentMaxAgeDays')->willReturn(0);

        $cutoffs = [];
        $caps = [];
        $select = $this->createStub(Select::class);
        foreach (['from', 'joinLeft', 'joinInner', 'group', 'order'] as $method) {
            $select->method($method)->willReturnSelf();
        }
        $select->method('where')->willReturnCallback(
            function (string $condition, mixed $value = null) use ($select, &$cutoffs): Select {
                if ($condition === 'wi.added_at <= ?') {
                    $cutoffs[] = (int) round((time() - (int) strtotime((string) $value)) / 86400);
                }

                return $select;
            }
        );
        $select->method('having')->willReturnCallback(
            function (string $condition, mixed $value = null) use ($select, &$caps): Select {
                if ($condition === 'reminders_sent < ?') {
                    $caps[] = $value;
                }

                return $select;
            }
        );
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->method('quoteIdentifier')->willReturnArgument(0);
        $connection->method('fetchOne')->willReturnCallback(
            static fn ($query): int => is_string($query) && str_contains($query, 'GET_LOCK') ? 1 : 0
        );
        $connection->method('fetchAll')->willReturnOnConsecutiveCalls(
            [['customer_id' => 5, 'event_key' => 'SKU-1', 'reminders_sent' => 0]],
            [['customer_id' => 6, 'event_key' => 'SKU-1', 'reminders_sent' => 0]]
        );

        $limits = [];
        $customerStoreFilter = $this->createStub(CustomerStoreFilter::class);
        $customerStoreFilter->method('apply')->willReturnCallback(
            function (Select $select, string $column, ?array $storeIds) use (&$limits): void {
                $limits[] = [$column, $storeIds];
            }
        );
        $customers = [];
        $dispatcher = $this->createStub(CampaignDispatcher::class);
        $dispatcher->method('dispatch')->willReturnCallback(
            function (string $trigger, array $context) use (&$customers): void {
                $customers[] = $context['customer_id'];
            }
        );

        $this->makeCron(
            $config,
            $this->makeResourceConnection($connection),
            $dispatcher,
            null,
            null,
            true,
            $customerStoreFilter,
            1,
            2,
            3
        )->execute();

        self::assertSame([['w.customer_id', [2]], ['w.customer_id', [3]]], $limits);
        self::assertSame([5, 9], $cutoffs);
        self::assertSame([1, 3], $caps);
        self::assertSame([5, 6], $customers);
    }

    private function makeCron(
        Config $config,
        ResourceConnection $resourceConnection,
        ?CampaignDispatcher $dispatcher = null,
        ?LoggerInterface $logger = null,
        ?RunTimeBudget $runTimeBudget = null,
        bool $hasListeners = true,
        ?CustomerStoreFilter $customerStoreFilter = null,
        int ...$storeIds
    ): SendWishlistAbandonmentReminders {
        $dispatcher ??= $this->createStub(CampaignDispatcher::class);
        $dispatcher->method('hasCampaignsForTrigger')->willReturnCallback(
            static fn (string $trigger): bool => $hasListeners && $trigger === CampaignTriggerInterface::TRIGGER_WISHLIST_ABANDONED
        );

        if ($runTimeBudget === null) {
            $runTimeBudget = $this->createStub(RunTimeBudget::class);
            $runTimeBudget->method('isPast')->willReturn(false);
        }

        return new SendWishlistAbandonmentReminders(
            $config,
            $resourceConnection,
            $dispatcher,
            $this->makeCronRunLogger($logger ?? $this->createStub(LoggerInterface::class)),
            new ReminderLogStore($resourceConnection),
            $runTimeBudget,
            $this->makeStoreSettingGroups(...$storeIds),
            $customerStoreFilter ?? $this->createStub(CustomerStoreFilter::class)
        );
    }
}
