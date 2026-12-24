<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Cron;

use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Customer\Api\Data\CustomerSearchResultsInterface;
use Magento\Framework\Api\SearchCriteria;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Mail\Template\TransportBuilder;
use Magento\Framework\Mail\TransportInterface;
use Magento\Framework\Translate\Inline\StateInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Ordo\Automation\Cron\SendReorderReminders;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\ConsentChannel;
use Ordo\Automation\Model\ConsentManager;
use Ordo\Automation\Model\ConsentTopic;
use Ordo\Automation\Model\CustomerMapBuilder;
use Ordo\Automation\Model\CustomerStoreResolver;
use Ordo\Automation\Model\Cron\ReminderEmailSender;
use Ordo\Automation\Model\Email\PendingMessageIdHolder;
use Ordo\Automation\Model\Cron\ReminderLogStore;
use Ordo\Automation\Model\Cron\RunTimeBudget;
use Ordo\Automation\Model\ReorderCycle;
use Ordo\Automation\Model\ResourceModel\ReorderCycle\Collection;
use Ordo\Automation\Model\ResourceModel\ReorderCycle\CollectionFactory;
use Ordo\Automation\Model\ReorderCycle\ReorderReminderTemplateVars;
use Ordo\Automation\Model\SalesRepEmailContext;
use Ordo\Automation\Model\TriggerOutcomeLogger;
use Ordo\Automation\Model\Cron\CronRunLogger;
use Ordo\Automation\Model\TestMode\SendTestMode;
use Psr\Log\LoggerInterface;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use Ordo\Automation\Test\Unit\Cron\MakesCronRunLoggerTrait;

class SendReorderRemindersTest extends TestCase
{
    use MakesCronRunLoggerTrait;
    use MakesStoreSettingGroupsTrait;

    private function makeSelect(): Select
    {
        $select = $this->createStub(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('where')->willReturnSelf();

        return $select;
    }

    /**
     * ReminderLogStore::claim() now wraps the count-check in GET_LOCK()/RELEASE_LOCK() - a raw
     * SQL string first arg to fetchOne(), unlike the count query's own Select object - so the
     * generic AdapterInterface mock these tests share needs to answer both distinctly instead of
     * one flat ->willReturn($n) for every fetchOne() call. $countResult is exactly what the old
     * flat stub used to mean: 0 = "not yet sent" (claim proceeds to insert), 1 = "already sent"
     * (claim refuses, no insert).
     */
    /**
     * The cheap reminderAlreadySentToday() pre-check passes (0), but claim()'s own re-check under
     * the lock returns 1 - another process claimed this cycle in between. Only the count query's
     * second call (the one inside claim()) should see 1.
     */
    private function stubFetchOneRaceLostInsideClaim(AdapterInterface $connection): void
    {
        // GET_LOCK() succeeds, and the real count query (inside claim()) finds the row already
        // claimed - both branches return a truthy 1, so a single flat stub covers both.
        $connection->method('fetchOne')->willReturn(1);
        // Passes the batch "already sent today" pre-filter (fetchExistingIds()) - this test's
        // own point is that claim()'s own re-check under the lock is the real guard, independent
        // of that pre-filter: another process claimed this exact cycle in the window between the
        // batch pre-filter running and claim() itself being reached.
        $connection->method('fetchCol')->willReturn([]);
    }

    private function stubFetchOne(AdapterInterface $connection, int $countResult): void
    {
        $connection->method('fetchOne')->willReturnCallback(
            fn ($query) => is_string($query) && str_contains($query, 'GET_LOCK') ? 1 : $countResult
        );
        // Default: nothing pre-filtered by the batch "already sent today" check
        // (fetchExistingIds()) - a test whose whole point is exercising that check overrides
        // this via stubFetchCol() below instead of calling this helper.
        $connection->method('fetchCol')->willReturn([]);
    }

    /**
     * For a test whose own point is the batch "already sent today" pre-filter
     * (fetchExistingIds()) itself, not claim()'s own re-check.
     */
    private function stubFetchCol(AdapterInterface $connection, array $alreadySentIds): void
    {
        $connection->method('fetchCol')->willReturn($alreadySentIds);
    }

    /**
     * @param CustomerInterface[] $customers
     */
    private function makeCustomerMapBuilder(array $customers): CustomerMapBuilder
    {
        $searchCriteria = $this->createStub(SearchCriteria::class);
        $searchCriteriaBuilder = $this->createStub(SearchCriteriaBuilder::class);
        $searchCriteriaBuilder->method('addFilter')->willReturnSelf();
        $searchCriteriaBuilder->method('create')->willReturn($searchCriteria);

        $searchResults = $this->createStub(CustomerSearchResultsInterface::class);
        $searchResults->method('getItems')->willReturn($customers);

        $customerRepository = $this->createStub(CustomerRepositoryInterface::class);
        $customerRepository->method('getList')->willReturn($searchResults);

        return new CustomerMapBuilder($customerRepository, $searchCriteriaBuilder);
    }

    private function makeConsentManager(bool $hasConsent = true): ConsentManager
    {
        $consentManager = $this->createStub(ConsentManager::class);
        $consentManager->method('hasTopicConsentForCustomers')->willReturnCallback(
            fn (array $customerIds) => array_fill_keys($customerIds, $hasConsent)
        );

        return $consentManager;
    }

    private function makeCustomerStoreResolver(): CustomerStoreResolver
    {
        $resolver = $this->createStub(CustomerStoreResolver::class);
        $resolver->method('resolveStoreId')->willReturn(null);

        return $resolver;
    }

    public function testExecuteSkipsWhenDisabled(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isReorderReminderEnabled')->willReturn(false);

        $collectionFactory = $this->createMock(CollectionFactory::class);
        $collectionFactory->expects(self::never())->method('create');

        $this->makeCron($config, $collectionFactory, $this->createStub(ResourceConnection::class))->execute();
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('ageLimits')]
    public function testLeavesOutCyclesOlderThanTheLimit(int $maxAgeDays, array $expected): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isReorderReminderEnabled')->willReturn(true);
        $config->method('getReorderMaxAgeDays')->willReturn($maxAgeDays);

        $oldest = [];
        $collection = $this->createStub(Collection::class);
        $collection->method('getSelect')->willReturn($this->createStub(Select::class));
        $collection->method('getIterator')->willReturn(new \ArrayIterator([]));
        $collection->method('addExpectedSinceFilter')->willReturnCallback(
            static function (string $date) use (&$oldest, $collection): Collection {
                $oldest[] = $date;

                return $collection;
            }
        );
        $collectionFactory = $this->createStub(CollectionFactory::class);
        $collectionFactory->method('create')->willReturn($collection);

        $this->makeCron($config, $collectionFactory, $this->createStub(ResourceConnection::class))->execute();

        self::assertSame($expected, $oldest);
    }

    /**
     * @return array<string, array{int, list<string>}>
     */
    public static function ageLimits(): array
    {
        return [
            'one day' => [1, [date('Y-m-d', (int) strtotime('-1 days'))]],
            'no limit' => [0, []],
        ];
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteSkipsCyclesAlreadyRemindedSinceLastOrder(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isReorderReminderEnabled')->willReturn(true);
        $config->method('getReorderLeadDays')->willReturn(2);

        $collection = $this->createMock(Collection::class);
        $collection->method('getSelect')->willReturn($this->createStub(Select::class));
        $collection->expects(self::once())->method('addDueTodayFilter');
        $collection->expects(self::once())->method('addNotRemindedSinceLastOrderFilter');
        $collection->method('getIterator')->willReturn(new \ArrayIterator([]));

        $collectionFactory = $this->createStub(CollectionFactory::class);
        $collectionFactory->method('create')->willReturn($collection);

        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $this->stubFetchOne($connection, 0);

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $this->makeCron($config, $collectionFactory, $resourceConnection)->execute();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteSendsReminderAndLogsIt(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isReorderReminderEnabled')->willReturn(true);
        $config->method('getReorderLeadDays')->willReturn(2);

        $cycle = $this->createStub(ReorderCycle::class);
        $cycle->method('getEntityId')->willReturn(3);
        $cycle->method('getCustomerId')->willReturn(5);
        $cycle->method('getSku')->willReturn('SKU-1');
        $cycle->method('getAvgIntervalDays')->willReturn(30);

        $collection = $this->createStub(Collection::class);
        $collection->method('getSelect')->willReturn($this->createStub(Select::class));
        $collection->method('addDueTodayFilter');
        $collection->method('getIterator')->willReturn(new \ArrayIterator([$cycle]));

        $collectionFactory = $this->createMock(CollectionFactory::class);
        $collectionFactory->method('create')->willReturn($collection);

        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $this->stubFetchOne($connection, 0);
        $connection->expects(self::once())->method('insert');

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')->with(self::stringContains('1 reorder reminders'));

        $this->makeCron($config, $collectionFactory, $resourceConnection, $logger)->execute();
    }

    /**
     * Regression: claim() itself, not just the cheap reminderAlreadySentToday() pre-check, must
     * be the real guard against a double-send - a race lost inside claim() (another process
     * claimed this cycle between the pre-check and the lock being acquired) must still skip the
     * reminder, not send it anyway.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteSkipsWhenClaimLosesTheRaceEvenThoughThePreCheckPassed(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isReorderReminderEnabled')->willReturn(true);
        $config->method('getReorderLeadDays')->willReturn(2);

        $cycle = $this->createStub(ReorderCycle::class);
        $cycle->method('getEntityId')->willReturn(3);
        $cycle->method('getCustomerId')->willReturn(5);
        $cycle->method('getSku')->willReturn('SKU-1');
        $cycle->method('getAvgIntervalDays')->willReturn(30);

        $collection = $this->createStub(Collection::class);
        $collection->method('getSelect')->willReturn($this->createStub(Select::class));
        $collection->method('addDueTodayFilter');
        $collection->method('getIterator')->willReturn(new \ArrayIterator([$cycle]));

        $collectionFactory = $this->createMock(CollectionFactory::class);
        $collectionFactory->method('create')->willReturn($collection);

        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $this->stubFetchOneRaceLostInsideClaim($connection);
        $connection->expects(self::never())->method('insert');

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $this->makeCron($config, $collectionFactory, $resourceConnection)->execute();
    }

    /**
     * Regression test for a real consent-bypass bug a code audit found: this cron used to have no
     * ConsentManager check at all.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteSkipsCycleWhenCustomerWithdrewEmailConsent(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isReorderReminderEnabled')->willReturn(true);
        $config->method('getReorderLeadDays')->willReturn(2);

        $cycle = $this->createStub(ReorderCycle::class);
        $cycle->method('getEntityId')->willReturn(3);
        $cycle->method('getCustomerId')->willReturn(5);

        $collection = $this->createStub(Collection::class);
        $collection->method('getSelect')->willReturn($this->createStub(Select::class));
        $collection->method('addDueTodayFilter');
        $collection->method('getIterator')->willReturn(new \ArrayIterator([$cycle]));

        $collectionFactory = $this->createMock(CollectionFactory::class);
        $collectionFactory->method('create')->willReturn($collection);

        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $this->stubFetchOne($connection, 0);
        $connection->expects(self::never())->method('insert');

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $customer = $this->createStub(CustomerInterface::class);
        $customer->method('getId')->willReturn(5);
        $customerMapBuilder = $this->makeCustomerMapBuilder([$customer]);

        $consentManager = $this->createMock(ConsentManager::class);
        $consentManager->expects(self::once())->method('hasTopicConsentForCustomers')->with([5], ConsentChannel::Email, ConsentTopic::AccountUpdates)->willReturn([5 => false]);

        (new SendReorderReminders(
            $config,
            $collectionFactory,
            $customerMapBuilder,
            new ReminderEmailSender(
                $this->createStub(TransportBuilder::class),
                $this->createStub(StoreManagerInterface::class),
                $this->createStub(StateInterface::class)
            , new PendingMessageIdHolder(),
                new SendTestMode($this->createStub(Config::class), $this->createStub(LoggerInterface::class))),
            new ReminderLogStore($resourceConnection),
            $this->createStub(SalesRepEmailContext::class),
            $consentManager,
            $this->createStub(TriggerOutcomeLogger::class),
            $this->makeCronRunLogger($this->createStub(LoggerInterface::class)),
            $this->makeCustomerStoreResolver(),
            $this->createStub(ReorderReminderTemplateVars::class),
            $this->createStub(RunTimeBudget::class),
            $this->makeStoreSettingGroups(),
            $this->makeCustomerStoreFilter()
        ))->execute();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteLogsZeroSentWhenNoCyclesAreDueToday(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isReorderReminderEnabled')->willReturn(true);
        $config->method('getReorderLeadDays')->willReturn(2);

        $collection = $this->createStub(Collection::class);
        $collection->method('getSelect')->willReturn($this->createStub(Select::class));
        $collection->method('addDueTodayFilter');
        $collection->method('getIterator')->willReturn(new \ArrayIterator([]));

        $collectionFactory = $this->createMock(CollectionFactory::class);
        $collectionFactory->method('create')->willReturn($collection);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')->with(self::stringContains('0 reorder reminders'));

        $this->makeCron($config, $collectionFactory, $this->createStub(ResourceConnection::class), $logger)
            ->execute();
    }

    /**
     * Regression: the batch "already sent today" pre-filter (fetchExistingIds()) must skip a
     * cycle it already found, before claim()/insert are ever reached.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteSkipsCycleAlreadyRemindedToday(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isReorderReminderEnabled')->willReturn(true);
        $config->method('getReorderLeadDays')->willReturn(2);

        $cycle = $this->createStub(ReorderCycle::class);
        $cycle->method('getEntityId')->willReturn(3);

        $collection = $this->createStub(Collection::class);
        $collection->method('getSelect')->willReturn($this->createStub(Select::class));
        $collection->method('addDueTodayFilter');
        $collection->method('getIterator')->willReturn(new \ArrayIterator([$cycle]));

        $collectionFactory = $this->createMock(CollectionFactory::class);
        $collectionFactory->method('create')->willReturn($collection);

        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $this->stubFetchCol($connection, [3]);
        $connection->expects(self::never())->method('fetchOne');
        $connection->expects(self::never())->method('insert');

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $this->makeCron($config, $collectionFactory, $resourceConnection)->execute();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteLogsErrorWhenSendingReminderThrows(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isReorderReminderEnabled')->willReturn(true);
        $config->method('getReorderLeadDays')->willReturn(2);

        $cycle = $this->createStub(ReorderCycle::class);
        $cycle->method('getEntityId')->willReturn(3);
        $cycle->method('getCustomerId')->willReturn(5);

        $collection = $this->createStub(Collection::class);
        $collection->method('getSelect')->willReturn($this->createStub(Select::class));
        $collection->method('addDueTodayFilter');
        $collection->method('getIterator')->willReturn(new \ArrayIterator([$cycle]));

        $collectionFactory = $this->createMock(CollectionFactory::class);
        $collectionFactory->method('create')->willReturn($collection);

        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $this->stubFetchOne($connection, 0);

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $customer = $this->createStub(CustomerInterface::class);
        $customer->method('getId')->willReturn(5);
        $customerMapBuilder = $this->makeCustomerMapBuilder([$customer]);

        $transportBuilder = $this->createStub(TransportBuilder::class);
        $transportBuilder->method('setTemplateIdentifier')->willThrowException(new \RuntimeException('send failed'));

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error');

        (new SendReorderReminders(
            $config,
            $collectionFactory,
            $customerMapBuilder,
            new ReminderEmailSender(
                $transportBuilder,
                $this->createStub(StoreManagerInterface::class),
                $this->createStub(StateInterface::class)
            , new PendingMessageIdHolder(),
                new SendTestMode($this->createStub(Config::class), $this->createStub(LoggerInterface::class))),
            new ReminderLogStore($resourceConnection),
            $this->createStub(SalesRepEmailContext::class),
            $this->makeConsentManager(),
            $this->createStub(TriggerOutcomeLogger::class),
            $this->makeCronRunLogger($logger),
            $this->makeCustomerStoreResolver(),
            $this->createStub(ReorderReminderTemplateVars::class),
            $this->createStub(RunTimeBudget::class),
            $this->makeStoreSettingGroups(),
            $this->makeCustomerStoreFilter()
        ))->execute();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteSkipsCycleWhenCustomerMissingFromBatchLookup(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isReorderReminderEnabled')->willReturn(true);
        $config->method('getReorderLeadDays')->willReturn(2);

        $cycle = $this->createStub(ReorderCycle::class);
        $cycle->method('getEntityId')->willReturn(3);
        $cycle->method('getCustomerId')->willReturn(5);

        $collection = $this->createStub(Collection::class);
        $collection->method('getSelect')->willReturn($this->createStub(Select::class));
        $collection->method('addDueTodayFilter');
        $collection->method('getIterator')->willReturn(new \ArrayIterator([$cycle]));

        $collectionFactory = $this->createMock(CollectionFactory::class);
        $collectionFactory->method('create')->willReturn($collection);

        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $this->stubFetchOne($connection, 0);
        $connection->expects(self::never())->method('insert');

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $customerMapBuilder = $this->makeCustomerMapBuilder([]);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('error');
        $logger->expects(self::once())->method('info')->with(self::stringContains('0 reorder reminders'));

        (new SendReorderReminders(
            $config,
            $collectionFactory,
            $customerMapBuilder,
            new ReminderEmailSender(
                $this->createStub(TransportBuilder::class),
                $this->createStub(StoreManagerInterface::class),
                $this->createStub(StateInterface::class)
            , new PendingMessageIdHolder(),
                new SendTestMode($this->createStub(Config::class), $this->createStub(LoggerInterface::class))),
            new ReminderLogStore($resourceConnection),
            $this->createStub(SalesRepEmailContext::class),
            $this->makeConsentManager(),
            $this->createStub(TriggerOutcomeLogger::class),
            $this->makeCronRunLogger($logger),
            $this->makeCustomerStoreResolver(),
            $this->createStub(ReorderReminderTemplateVars::class),
            $this->createStub(RunTimeBudget::class),
            $this->makeStoreSettingGroups(),
            $this->makeCustomerStoreFilter()
        ))->execute();
    }

    private function makeCron(
        Config $config,
        CollectionFactory $collectionFactory,
        ResourceConnection $resourceConnection,
        ?LoggerInterface $logger = null
    ): SendReorderReminders {
        $customer = $this->createStub(CustomerInterface::class);
        $customer->method('getId')->willReturn(5);
        $customer->method('getFirstname')->willReturn('Jan');
        $customer->method('getEmail')->willReturn('jan@example.com');

        $customerMapBuilder = $this->makeCustomerMapBuilder([$customer]);

        $store = $this->createStub(Store::class);
        $store->method('getId')->willReturn(1);
        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);

        $transportBuilder = $this->createStub(TransportBuilder::class);
        $transportBuilder->method('setTemplateIdentifier')->willReturnSelf();
        $transportBuilder->method('setTemplateOptions')->willReturnSelf();
        $transportBuilder->method('setTemplateVars')->willReturnSelf();
        $transportBuilder->method('setFromByScope')->willReturnSelf();
        $transportBuilder->method('addTo')->willReturnSelf();
        $transportBuilder->method('getTransport')->willReturn($this->createStub(TransportInterface::class));

        $salesRepEmailContext = $this->createStub(SalesRepEmailContext::class);
        $salesRepEmailContext->method('getForCustomer')->willReturn([]);

        return new SendReorderReminders(
            $config,
            $collectionFactory,
            $customerMapBuilder,
            new ReminderEmailSender(
                $transportBuilder,
                $storeManager,
                $this->createStub(StateInterface::class),
                new PendingMessageIdHolder(),
                new SendTestMode($this->createStub(Config::class), $this->createStub(LoggerInterface::class))
            ),
            new ReminderLogStore($resourceConnection),
            $salesRepEmailContext,
            $this->makeConsentManager(),
            $this->createStub(TriggerOutcomeLogger::class),
            $this->makeCronRunLogger($logger ?? $this->createStub(LoggerInterface::class)),
            $this->makeCustomerStoreResolver(),
            $this->createStub(ReorderReminderTemplateVars::class),
            $this->createStub(RunTimeBudget::class),
            $this->makeStoreSettingGroups(),
            $this->makeCustomerStoreFilter()
        );
    }
}
