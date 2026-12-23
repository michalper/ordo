<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Cron;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Ordo\Automation\Cron\SendBrowseAbandonmentReminders;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\CampaignDispatcher;
use Ordo\Automation\Model\Cron\CronRunLogger;
use Ordo\Automation\Model\Cron\CustomerStoreFilter;
use Ordo\Automation\Model\Cron\ReminderLogStore;
use Ordo\Automation\Model\Cron\RunTimeBudget;
use Psr\Log\LoggerInterface;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use Ordo\Automation\Test\Unit\Cron\MakesCronRunLoggerTrait;

class SendBrowseAbandonmentRemindersTest extends TestCase
{
    use MakesCronRunLoggerTrait;
    use MakesStoreSettingGroupsTrait;

    private function makeSelect(): Select
    {
        $select = $this->createStub(Select::class);
        $select->method('from')->willReturnSelf();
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
        $config->method('isBrowseAbandonmentEnabled')->willReturn(false);

        $resourceConnection = $this->createMock(ResourceConnection::class);
        $resourceConnection->expects(self::never())->method('getConnection');

        $this->makeCron($config, $resourceConnection)->execute();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteDispatchesCampaignForViewedProduct(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isBrowseAbandonmentEnabled')->willReturn(true);
        $config->method('getBrowseAbandonmentDelayMinutes')->willReturn(60);
        $config->method('getBrowseAbandonmentMaxReminders')->willReturn(1);

        $connection = $this->makeConnection([
            ['customer_id' => 5, 'event_key' => 'SKU-1', 'reminders_sent' => 0],
        ]);
        $connection->expects(self::once())->method('insert');

        $resourceConnection = $this->makeResourceConnection($connection);

        $dispatcher = $this->createMock(CampaignDispatcher::class);
        $dispatcher->expects(self::once())->method('dispatch')->with('browse_abandoned', [
            'customer_id' => 5,
            'product_sku' => 'SKU-1',
        ]);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')->with(self::stringContains('1 browse abandonment triggers'));

        $this->makeCron($config, $resourceConnection, $dispatcher, $logger)->execute();
    }

    /**
     * The reminder log is joined onto every view of the product, so the sent-reminder count has
     * to count distinct log rows - a plain COUNT counted one sent reminder once per view and
     * stopped follow-ups too early when max reminders is above 1.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testRemindersSentCountsDistinctLogRowsNotJoinedViews(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isBrowseAbandonmentEnabled')->willReturn(true);
        $config->method('getBrowseAbandonmentDelayMinutes')->willReturn(60);
        $config->method('getBrowseAbandonmentMaxReminders')->willReturn(2);

        $joinedColumns = null;
        $select = $this->createStub(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('joinLeft')->willReturnCallback(
            function ($name, $cond, $cols) use (&$joinedColumns, &$select) {
                $joinedColumns = $cols;
                return $select;
            }
        );
        $select->method('where')->willReturnSelf();
        $select->method('group')->willReturnSelf();
        $select->method('having')->willReturnSelf();
        $select->method('order')->willReturnSelf();

        $this->makeCron($config, $this->makeResourceConnection($this->makeConnection([], 0, $select)))->execute();

        self::assertIsArray($joinedColumns);
        self::assertArrayHasKey('reminders_sent', $joinedColumns);
        self::assertSame('COUNT(DISTINCT l.entity_id)', (string) $joinedColumns['reminders_sent']);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteLogsErrorAndRollsBackClaimWhenDispatchThrows(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isBrowseAbandonmentEnabled')->willReturn(true);
        $config->method('getBrowseAbandonmentDelayMinutes')->willReturn(60);
        $config->method('getBrowseAbandonmentMaxReminders')->willReturn(1);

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
     * reminders_sent before either logged) dispatch the same customer/product twice - the claim's
     * atomic re-check for a log row written since this run started must make the loser skip.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteDoesNotDispatchWhenAConcurrentRunAlreadyClaimedTheRow(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isBrowseAbandonmentEnabled')->willReturn(true);
        $config->method('getBrowseAbandonmentDelayMinutes')->willReturn(60);
        $config->method('getBrowseAbandonmentMaxReminders')->willReturn(1);

        $connection = $this->makeConnection(
            [['customer_id' => 5, 'event_key' => 'SKU-1', 'reminders_sent' => 0]],
            concurrentClaimCount: 1
        );
        $connection->expects(self::never())->method('insert');

        $resourceConnection = $this->makeResourceConnection($connection);

        $dispatcher = $this->createMock(CampaignDispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')->with(self::stringContains('0 browse abandonment triggers'));

        $this->makeCron($config, $resourceConnection, $dispatcher, $logger)->execute();
    }

    /**
     * A row another overlapping run already claimed is skipped, and the rows after it are still
     * handled.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteKeepsGoingAfterARowAnotherRunAlreadyClaimed(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isBrowseAbandonmentEnabled')->willReturn(true);
        $config->method('getBrowseAbandonmentDelayMinutes')->willReturn(60);
        $config->method('getBrowseAbandonmentMaxReminders')->willReturn(1);

        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->method('quoteIdentifier')->willReturnCallback(fn (string $s) => "`{$s}`");
        $connection->method('quoteInto')->willReturnCallback(
            fn (string $text, $value) => str_replace('?', "'{$value}'", $text)
        );
        $connection->method('fetchAll')->willReturn([
            ['customer_id' => 5, 'event_key' => 'SKU-TAKEN', 'reminders_sent' => 0, 'last_event_at' => '2026-12-18 10:00:00'],
            ['customer_id' => 7, 'event_key' => 'SKU-FREE', 'reminders_sent' => 0, 'last_event_at' => '2026-12-18 09:00:00'],
        ]);
        // The first row's claim re-check finds a log row another run wrote; the second's doesn't.
        $claimChecks = 0;
        $connection->method('fetchOne')->willReturnCallback(
            function ($query) use (&$claimChecks) {
                if (is_string($query) && str_contains($query, 'GET_LOCK')) {
                    return 1;
                }

                return $claimChecks++ === 0 ? 1 : 0;
            }
        );

        $dispatcher = $this->createMock(CampaignDispatcher::class);
        $dispatcher->expects(self::once())->method('dispatch')
            ->with('browse_abandoned', ['customer_id' => 7, 'product_sku' => 'SKU-FREE']);

        $this->makeCron($config, $this->makeResourceConnection($connection), $dispatcher)->execute();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteDispatchesNothingWhenNoRowsFound(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isBrowseAbandonmentEnabled')->willReturn(true);
        $config->method('getBrowseAbandonmentDelayMinutes')->willReturn(60);
        $config->method('getBrowseAbandonmentMaxReminders')->willReturn(1);

        $connection = $this->makeConnection([]);
        $connection->expects(self::never())->method('insert');

        $resourceConnection = $this->makeResourceConnection($connection);

        $dispatcher = $this->createMock(CampaignDispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')->with(self::stringContains('0 browse abandonment triggers'));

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
        $config->method('isBrowseAbandonmentEnabled')->willReturn(true);
        $config->method('getBrowseAbandonmentDelayMinutes')->willReturn(60);
        $config->method('getBrowseAbandonmentMaxReminders')->willReturn(1);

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
                self::assertSame('browse_abandoned', $trigger);
                if ($context['product_sku'] === 'SKU-FAILS') {
                    throw new \RuntimeException('dispatch failed');
                }
                $dispatched[] = $context['customer_id'] . ':' . $context['product_sku'];
            }
        );

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')
            ->with(self::stringContains('dispatched 2 browse abandonment triggers (1 more items covered'));

        $this->makeCron($config, $resourceConnection, $dispatcher, $logger)->execute();

        self::assertSame(['5:SKU-NEWEST', '7:SKU-NEXT'], $dispatched);
        self::assertSame(['e' => 'ordo_visitor_event'], $fromCalls[0][0]);
        $columns = $fromCalls[0][1];
        self::assertSame(['customer_id', 'event_key'], [$columns[0], $columns[1]]);
        self::assertSame('MAX(e.created_at)', (string) $columns['last_event_at']);
    }

    public function testExecuteScansNothingWhenNoCampaignListens(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isBrowseAbandonmentEnabled')->willReturn(true);

        $resourceConnection = $this->createMock(ResourceConnection::class);
        $resourceConnection->expects(self::never())->method('getConnection');

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('info');

        $this->makeCron($config, $resourceConnection, logger: $logger, hasListeners: false)->execute();
    }

    /**
     * Past the deadline no new customer is dispatched (their rows stay unclaimed for the next
     * run), but an already-dispatched customer's older items are still logged as handled - left
     * unclaimed, they would come back next run as a second trigger for that customer.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteTakesNoNewCustomersAfterTheDeadlineButStillCoversDispatchedOnes(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isBrowseAbandonmentEnabled')->willReturn(true);
        $config->method('getBrowseAbandonmentDelayMinutes')->willReturn(60);
        $config->method('getBrowseAbandonmentMaxReminders')->willReturn(1);

        $connection = $this->makeConnection([
            ['customer_id' => 5, 'event_key' => 'SKU-A', 'reminders_sent' => 0, 'last_event_at' => '2026-12-18 10:00:00'],
            ['customer_id' => 7, 'event_key' => 'SKU-B', 'reminders_sent' => 0, 'last_event_at' => '2026-12-18 09:00:00'],
            ['customer_id' => 5, 'event_key' => 'SKU-C', 'reminders_sent' => 0, 'last_event_at' => '2026-12-18 08:00:00'],
            ['customer_id' => 9, 'event_key' => 'SKU-D', 'reminders_sent' => 0, 'last_event_at' => '2026-12-18 07:00:00'],
        ]);
        $inserted = [];
        $connection->method('insert')->willReturnCallback(
            static function (string $table, array $data) use (&$inserted): int {
                $inserted[] = $data['event_key'];

                return 1;
            }
        );

        $budget = $this->createMock(RunTimeBudget::class);
        $budget->expects(self::once())->method('deadline')->with(240)->willReturn(1000);
        $budget->expects(self::exactly(2))->method('isPast')->with(1000)
            ->willReturnOnConsecutiveCalls(false, true);

        $dispatched = [];
        $dispatcher = $this->createMock(CampaignDispatcher::class);
        $dispatcher->method('dispatch')->willReturnCallback(
            static function (string $trigger, array $context) use (&$dispatched): void {
                $dispatched[] = $context['product_sku'];
            }
        );

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')->with(
            'Ordo_Automation: dispatched 1 browse abandonment triggers (1 more items covered by a trigger'
                . ' already sent to the same customer), continuing next run.'
        );

        $this->makeCron($config, $this->makeResourceConnection($connection), $dispatcher, $logger, $budget)
            ->execute();

        self::assertSame(['SKU-A'], $dispatched);
        self::assertSame(['SKU-A', 'SKU-C'], $inserted);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testEachStoreViewUsesItsOwnSettings(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isBrowseAbandonmentEnabled')->willReturnCallback(
            static fn (?int $storeId): bool => $storeId !== 1
        );
        $config->method('getBrowseAbandonmentDelayMinutes')->willReturnCallback(
            static fn (?int $storeId): int => $storeId === 2 ? 5 : 9
        );
        $config->method('getBrowseAbandonmentMaxReminders')->willReturnCallback(
            static fn (?int $storeId): int => $storeId === 2 ? 1 : 3
        );

        $cutoffs = [];
        $caps = [];
        $select = $this->createStub(Select::class);
        foreach (['from', 'joinLeft', 'joinInner', 'group', 'order'] as $method) {
            $select->method($method)->willReturnSelf();
        }
        $select->method('where')->willReturnCallback(
            function (string $condition, mixed $value = null) use ($select, &$cutoffs): Select {
                if ($condition === 'e.created_at <= ?') {
                    $cutoffs[] = (int) round((time() - (int) strtotime((string) $value)) / 60);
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

        self::assertSame([['e.customer_id', [2]], ['e.customer_id', [3]]], $limits);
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
    ): SendBrowseAbandonmentReminders {
        $dispatcher ??= $this->createStub(CampaignDispatcher::class);
        $dispatcher->method('hasCampaignsForTrigger')->willReturnCallback(
            static fn (string $trigger): bool => $hasListeners && $trigger === 'browse_abandoned'
        );

        if ($runTimeBudget === null) {
            $runTimeBudget = $this->createStub(RunTimeBudget::class);
            $runTimeBudget->method('isPast')->willReturn(false);
        }

        return new SendBrowseAbandonmentReminders(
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
