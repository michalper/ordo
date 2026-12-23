<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Cron;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Ordo\Automation\Cron\SendCheckoutAbandonmentReminders;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\CampaignDispatcher;
use Ordo\Automation\Model\Cron\ReminderLogStore;
use Ordo\Automation\Model\Cron\RunTimeBudget;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class SendCheckoutAbandonmentRemindersTest extends TestCase
{
    use MakesCronRunLoggerTrait;

    private function makeSelect(): Select
    {
        $select = $this->createStub(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('joinLeft')->willReturnSelf();
        $select->method('where')->willReturnSelf();
        $select->method('group')->willReturnSelf();
        $select->method('having')->willReturnSelf();

        return $select;
    }

    /**
     * Same reasoning SendAbandonedCartRemindersTest's own stubFetchOne() documents - claimUnderLimit()
     * wraps its count check in GET_LOCK()/RELEASE_LOCK(), a raw SQL string fetchOne() call distinct
     * from the batch SELECT's own Select-object fetchOne()/fetchAll() calls.
     */
    private function stubFetchOne(AdapterInterface $connection, int $countResult): void
    {
        $connection->method('fetchOne')->willReturnCallback(
            fn ($query) => is_string($query) && str_contains($query, 'GET_LOCK') ? 1 : $countResult
        );
    }

    private function makeConfig(): Config
    {
        $config = $this->createStub(Config::class);
        $config->method('isCheckoutAbandonmentEnabled')->willReturn(true);
        $config->method('getCheckoutAbandonmentDelayMinutes')->willReturn(60);
        $config->method('getCheckoutAbandonmentMinSubtotal')->willReturn(0.0);
        $config->method('getCheckoutAbandonmentMaxReminders')->willReturn(1);
        $config->method('getCheckoutAbandonmentMaxAgeDays')->willReturn(30);

        return $config;
    }

    private function makeResourceConnection(AdapterInterface $connection): ResourceConnection
    {
        $resourceConnection = $this->createMock(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        return $resourceConnection;
    }

    /**
     * @param list<int> $storeIds
     */
    private function makeStoreManager(array $storeIds = [1]): StoreManagerInterface
    {
        $stores = [];
        foreach ($storeIds as $storeId) {
            $store = $this->createStub(Store::class);
            $store->method('getId')->willReturn($storeId);
            $stores[] = $store;
        }
        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getStores')->willReturn($stores);

        return $storeManager;
    }

    private function makeCron(
        Config $config,
        ResourceConnection $resourceConnection,
        ?CampaignDispatcher $dispatcher = null,
        ?LoggerInterface $logger = null,
        ?StoreManagerInterface $storeManager = null,
        bool $hasCampaign = true,
        ?RunTimeBudget $runTimeBudget = null
    ): SendCheckoutAbandonmentReminders {
        $dispatcher ??= $this->createStub(CampaignDispatcher::class);
        $dispatcher->method('hasCampaignsForTrigger')->willReturn($hasCampaign);

        return new SendCheckoutAbandonmentReminders(
            $config,
            $resourceConnection,
            $dispatcher,
            $this->makeCronRunLogger($logger ?? $this->createStub(LoggerInterface::class)),
            new ReminderLogStore($resourceConnection),
            $storeManager ?? $this->makeStoreManager(),
            $runTimeBudget ?? $this->createStub(RunTimeBudget::class)
        );
    }

    /**
     * @param array<int, array{0: string, 1: mixed}> $whereCalls
     * @param array<int, array{0: mixed, 1: mixed}> $fromCalls
     */
    private function makeRecordingSelect(array &$whereCalls, array &$fromCalls = []): Select
    {
        $select = $this->createStub(Select::class);
        $select->method('from')->willReturnCallback(
            static function (mixed $table, mixed $columns) use ($select, &$fromCalls): Select {
                $fromCalls[] = [$table, $columns];

                return $select;
            }
        );
        $select->method('joinLeft')->willReturnSelf();
        $select->method('group')->willReturnSelf();
        $select->method('having')->willReturnSelf();
        $select->method('where')->willReturnCallback(
            function (string $condition, mixed $value = null) use ($select, &$whereCalls): Select {
                $whereCalls[] = [$condition, $value];

                return $select;
            }
        );

        return $select;
    }

    /**
     * Every setting can differ per store view: each store view's carts are read with that store
     * view's own settings, and a store view that turned the feature off is skipped without
     * stopping the others.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteAppliesEachStoreViewsOwnSettingsToItsOwnCarts(): void
    {
        $config = $this->createMock(Config::class);
        $config->method('isCheckoutAbandonmentEnabled')->willReturnMap([[1, false], [2, true]]);
        $config->expects(self::once())->method('getCheckoutAbandonmentDelayMinutes')->with(2)->willReturn(120);
        $config->expects(self::once())->method('getCheckoutAbandonmentMinSubtotal')->with(2)->willReturn(50.0);
        $config->expects(self::once())->method('getCheckoutAbandonmentMaxReminders')->with(2)->willReturn(1);
        $config->expects(self::once())->method('getCheckoutAbandonmentMaxAgeDays')->with(2)->willReturn(0);

        $whereCalls = [];
        $fromCalls = [];
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeRecordingSelect($whereCalls, $fromCalls));
        $connection->expects(self::once())->method('fetchAll')->willReturn([]);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')
            ->with('Ordo_Automation: dispatched 0 checkout_abandoned trigger(s).');

        $this->makeCron(
            $config,
            $this->makeResourceConnection($connection),
            null,
            $logger,
            $this->makeStoreManager([1, 2])
        )->execute();

        self::assertContains(['q.store_id = ?', 2], $whereCalls);
        self::assertContains(['q.base_subtotal >= ?', 50.0], $whereCalls);
        self::assertContains(
            [['q' => 'quote'], ['quote_id' => 'q.entity_id', 'customer_id', 'base_subtotal']],
            $fromCalls
        );
    }

    /**
     * Carts last touched before the delay plus the max age are left out of the query; 0 means no
     * limit, so no age condition at all.
     *
     * @return array<string, array{int, string|null}>
     */
    public static function maxAgeProvider(): array
    {
        return [
            'default 30 days' => [30, '-120 minutes -30 days'],
            'custom 7 days' => [7, '-120 minutes -7 days'],
            'one day' => [1, '-120 minutes -1 days'],
            'no limit' => [0, null],
        ];
    }

    #[DataProvider('maxAgeProvider')]
    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteSkipsCartsOlderThanTheMaxAge(int $maxAgeDays, ?string $expectedOffset): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isCheckoutAbandonmentEnabled')->willReturn(true);
        $config->method('getCheckoutAbandonmentDelayMinutes')->willReturn(120);
        $config->method('getCheckoutAbandonmentMinSubtotal')->willReturn(0.0);
        $config->method('getCheckoutAbandonmentMaxReminders')->willReturn(1);
        $config->method('getCheckoutAbandonmentMaxAgeDays')->willReturnMap([[1, $maxAgeDays]]);

        $whereCalls = [];
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeRecordingSelect($whereCalls));
        $connection->method('fetchAll')->willReturn([]);

        $before = strtotime((string) $expectedOffset);
        $this->makeCron($config, $this->makeResourceConnection($connection))->execute();
        $after = strtotime((string) $expectedOffset);

        $lowerBounds = array_values(array_filter(
            $whereCalls,
            static fn (array $call): bool => $call[0] === 'q.updated_at >= ?'
        ));
        if ($expectedOffset === null) {
            self::assertSame([], $lowerBounds);

            return;
        }
        self::assertCount(1, $lowerBounds);
        self::assertIsString($lowerBounds[0][1]);
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $lowerBounds[0][1]);
        $oldest = strtotime($lowerBounds[0][1]);
        self::assertGreaterThanOrEqual($before, $oldest);
        self::assertLessThanOrEqual($after, $oldest);
    }

    public function testExecuteSkipsEntirelyWhenDisabled(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isCheckoutAbandonmentEnabled')->willReturn(false);

        $resourceConnection = $this->createMock(ResourceConnection::class);
        $resourceConnection->expects(self::never())->method('getConnection');

        $this->makeCron($config, $resourceConnection)->execute();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteDispatchesTriggerForADueQuote(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->method('fetchAll')->willReturn([
            ['quote_id' => 10, 'customer_id' => 5, 'base_subtotal' => '150.0000', 'reminders_sent' => 0],
        ]);
        $this->stubFetchOne($connection, 0);
        $connection->expects(self::once())->method('insert');

        $dispatcher = $this->createMock(CampaignDispatcher::class);
        $dispatcher->expects(self::once())->method('dispatch')->with('checkout_abandoned', self::identicalTo([
            'customer_id' => 5,
            'cart_subtotal' => 150.0,
        ]));

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')->with(self::stringContains('1 checkout_abandoned'));

        $this->makeCron($this->makeConfig(), $this->makeResourceConnection($connection), $dispatcher, $logger)
            ->execute();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteSkipsAQuoteAlreadyAtTheMaxReminderLimit(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->method('fetchAll')->willReturn([
            ['quote_id' => 10, 'customer_id' => 5, 'base_subtotal' => 150.0, 'reminders_sent' => 1],
        ]);
        // 1 already-logged reminder >= the configured max of 1 - claimUnderLimit() must refuse.
        $this->stubFetchOne($connection, 1);
        $connection->expects(self::never())->method('insert');

        $dispatcher = $this->createMock(CampaignDispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');

        $this->makeCron($this->makeConfig(), $this->makeResourceConnection($connection), $dispatcher)->execute();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteLogsFailureAndContinuesWhenDispatchThrows(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->method('fetchAll')->willReturn([
            ['quote_id' => 10, 'customer_id' => 5, 'base_subtotal' => 150.0, 'reminders_sent' => 0],
        ]);
        $this->stubFetchOne($connection, 0);
        $connection->expects(self::once())->method('insert');
        $connection->expects(self::once())->method('delete');

        $dispatcher = $this->createMock(CampaignDispatcher::class);
        $dispatcher->method('dispatch')->willThrowException(new \RuntimeException('boom'));

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error');
        $logger->expects(self::once())->method('info')->with(self::stringContains('0 checkout_abandoned'));

        $this->makeCron($this->makeConfig(), $this->makeResourceConnection($connection), $dispatcher, $logger)
            ->execute();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteReadsNoCartsWhenNoCampaignListens(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects(self::never())->method('select');

        $this->makeCron($this->makeConfig(), $this->makeResourceConnection($connection), hasCampaign: false)
            ->execute();
    }

    /**
     * Time runs out after the first cart: the second one is not claimed and the second store's
     * carts are not even read, so both are due again on the next run.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteStopsWhenTheRunIsOutOfTime(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->expects(self::once())->method('fetchAll')->willReturn([
            ['quote_id' => 10, 'customer_id' => 5, 'base_subtotal' => 150.0, 'reminders_sent' => 0],
            ['quote_id' => 11, 'customer_id' => 6, 'base_subtotal' => 150.0, 'reminders_sent' => 0],
            ['quote_id' => 12, 'customer_id' => 7, 'base_subtotal' => 150.0, 'reminders_sent' => 0],
        ]);
        $this->stubFetchOne($connection, 0);
        $connection->expects(self::once())->method('insert');
        $budget = $this->createMock(RunTimeBudget::class);
        $budget->expects(self::once())->method('deadline')->with(240)->willReturn(1000);
        // Once per store and once per cart until it says stop, then nothing asks again.
        $budget->expects(self::exactly(4))->method('isPast')->with(1000)->willReturnOnConsecutiveCalls(false, false, true, true);

        $this->makeCron(
            $this->makeConfig(),
            $this->makeResourceConnection($connection),
            storeManager: $this->makeStoreManager([1, 2, 3]),
            runTimeBudget: $budget
        )->execute();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteCountsTheTriggersOfEveryStore(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->method('fetchAll')->willReturnOnConsecutiveCalls(
            [
                ['quote_id' => 10, 'customer_id' => 5, 'base_subtotal' => 150.0, 'reminders_sent' => 0],
                ['quote_id' => 11, 'customer_id' => 6, 'base_subtotal' => 150.0, 'reminders_sent' => 0],
            ],
            [['quote_id' => 12, 'customer_id' => 7, 'base_subtotal' => 150.0, 'reminders_sent' => 0]]
        );
        $this->stubFetchOne($connection, 0);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')->with(self::stringContains('dispatched 3 checkout_abandoned'));

        $this->makeCron(
            $this->makeConfig(),
            $this->makeResourceConnection($connection),
            logger: $logger,
            storeManager: $this->makeStoreManager([1, 2])
        )->execute();
    }
}
