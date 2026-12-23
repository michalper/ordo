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
use Ordo\Automation\Cron\SendOfferExpiryReminders;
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
use Ordo\Automation\Model\Offer;
use Ordo\Automation\Model\ResourceModel\Offer\Collection;
use Ordo\Automation\Model\ResourceModel\Offer\CollectionFactory;
use Ordo\Automation\Model\SalesRepEmailContext;
use Ordo\Automation\Model\TriggerOutcomeLogger;
use Ordo\Automation\Model\Cron\CronRunLogger;
use Ordo\Automation\Model\TestMode\SendTestMode;
use Psr\Log\LoggerInterface;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use Ordo\Automation\Test\Unit\Cron\MakesCronRunLoggerTrait;

class SendOfferExpiryRemindersTest extends TestCase
{
    use MakesCronRunLoggerTrait;
    use MakesStoreSettingGroupsTrait;

    /** @var array<string, mixed> variables of the last mail */
    private array $sentVars = [];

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
    private function stubFetchOne(AdapterInterface $connection, int $countResult): void
    {
        $connection->method('fetchOne')->willReturnCallback(
            fn ($query) => is_string($query) && str_contains($query, 'GET_LOCK') ? 1 : $countResult
        );
        // Default: nothing pre-filtered by the batch "already sent" check (fetchExistingIdGroupPairs()) -
        // a test whose whole point is exercising that check sets fetchAll() itself
        // instead of calling this helper.
        $connection->method('fetchAll')->willReturn([]);
    }

    /**
     * Another process claimed this exact offer/reminder-type in the window between the batch
     * pre-filter (fetchExistingIdGroupPairs()) running and claim() itself being reached - claim()'s own
     * re-check under the lock is the real guard, independent of that pre-filter.
     */
    private function stubFetchOneRaceLostInsideClaim(AdapterInterface $connection): void
    {
        // GET_LOCK() succeeds, and the real count query (inside claim()) finds the row already
        // claimed - both branches return a truthy 1, so a single flat stub covers both.
        $connection->method('fetchOne')->willReturn(1);
        $connection->method('fetchAll')->willReturn([]);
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
        $config->method('isOfferReminderEnabled')->willReturn(false);

        $collectionFactory = $this->createMock(CollectionFactory::class);
        $collectionFactory->expects(self::never())->method('create');

        $this->makeCron($config, $collectionFactory, $this->createStub(ResourceConnection::class))->execute();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteSendsReminderForExpiringOffer(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isOfferReminderEnabled')->willReturn(true);
        $config->method('getOfferLeadDays')->willReturn(2);
        $config->method('getOfferMaxSelfExtensions')->willReturn(1);

        $offer = $this->createStub(Offer::class);
        $offer->method('getEntityId')->willReturn(4);
        $offer->method('getCustomerId')->willReturn(5);
        $offer->method('getReference')->willReturn('OFR-1');
        $offer->method('getTotal')->willReturn(1234.5);
        $offer->method('getCurrencyCode')->willReturn('PLN');
        $offer->method('getExpiresAt')->willReturn('2026-03-01');
        $offer->method('canSelfExtend')->willReturn(true);

        $collection = $this->createStub(Collection::class);
        $collection->method('getSelect')->willReturn($this->createStub(Select::class));
        $collection->method('addExpiringOnFilter');
        $collection->method('getIterator')->willReturn(new \ArrayIterator([$offer]));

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
        $logger->expects(self::once())->method('info')->with(self::stringContains('1 offer expiry reminders'));

        $this->makeCron($config, $collectionFactory, $resourceConnection, $logger)->execute();

        self::assertSame([
            'customer_name' => 'Jan',
            'offer_reference' => 'OFR-1',
            'offer_total' => '1,234.50',
            'offer_currency' => 'PLN',
            'offer_expires_at' => '2026-03-01',
            'can_self_extend' => true,
            'sender_name' => 'Ann',
        ], array_diff_key($this->sentVars, ['store' => 1]));
    }

    /**
     * Regression: claim() itself, not just the cheap reminderAlreadySent() pre-check, must be the
     * real guard against a double-send - a race lost inside claim() (another process claimed
     * this offer/reminder-type between the pre-check and the lock being acquired) must still skip
     * the reminder, not send it anyway.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteSkipsWhenClaimLosesTheRaceEvenThoughThePreCheckPassed(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isOfferReminderEnabled')->willReturn(true);
        $config->method('getOfferLeadDays')->willReturn(2);
        $config->method('getOfferMaxSelfExtensions')->willReturn(1);

        $offer = $this->createStub(Offer::class);
        $offer->method('getEntityId')->willReturn(4);
        $offer->method('getCustomerId')->willReturn(5);
        $offer->method('canSelfExtend')->willReturn(true);

        $collection = $this->createStub(Collection::class);
        $collection->method('getSelect')->willReturn($this->createStub(Select::class));
        $collection->method('addExpiringOnFilter');
        $collection->method('getIterator')->willReturn(new \ArrayIterator([$offer]));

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
    public function testExecuteSkipsOfferWhenCustomerWithdrewEmailConsent(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isOfferReminderEnabled')->willReturn(true);
        $config->method('getOfferLeadDays')->willReturn(2);

        $offer = $this->createStub(Offer::class);
        $offer->method('getEntityId')->willReturn(4);
        $offer->method('getCustomerId')->willReturn(5);

        $collection = $this->createStub(Collection::class);
        $collection->method('getSelect')->willReturn($this->createStub(Select::class));
        $collection->method('addExpiringOnFilter');
        $collection->method('getIterator')->willReturn(new \ArrayIterator([$offer]));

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
        $consentManager->expects(self::once())->method('hasTopicConsentForCustomers')->with([5], ConsentChannel::Email, ConsentTopic::Promotional)->willReturn([5 => false]);

        (new SendOfferExpiryReminders(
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
            $this->createStub(RunTimeBudget::class),
            $this->makeStoreSettingGroups(),
            $this->makeCustomerStoreFilter()
        ))->execute();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteLogsZeroSentWhenNoOffersAreExpiring(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isOfferReminderEnabled')->willReturn(true);
        $config->method('getOfferLeadDays')->willReturn(2);

        $collection = $this->createStub(Collection::class);
        $collection->method('getSelect')->willReturn($this->createStub(Select::class));
        $collection->method('addExpiringOnFilter');
        $collection->method('getIterator')->willReturn(new \ArrayIterator([]));

        $collectionFactory = $this->createMock(CollectionFactory::class);
        $collectionFactory->method('create')->willReturn($collection);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')->with(self::stringContains('0 offer expiry reminders'));

        $this->makeCron($config, $collectionFactory, $this->createStub(ResourceConnection::class), $logger)
            ->execute();
    }

    #[AllowMockObjectsWithoutExpectations]
    /**
     * Regression: the batch "already sent" pre-filter (fetchExistingIdGroupPairs()) must skip an offer it
     * already found, before claim()/insert are ever reached.
     */
    public function testExecuteSkipsAlreadyRemindedOffer(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isOfferReminderEnabled')->willReturn(true);
        $config->method('getOfferLeadDays')->willReturn(2);

        $offer = $this->createStub(Offer::class);
        $offer->method('getEntityId')->willReturn(4);
        $offer->method('getExpiresAt')->willReturn('2026-03-01');

        $collection = $this->createStub(Collection::class);
        $collection->method('getSelect')->willReturn($this->createStub(Select::class));
        $collection->method('addExpiringOnFilter');
        $collection->method('getIterator')->willReturn(new \ArrayIterator([$offer]));

        $collectionFactory = $this->createMock(CollectionFactory::class);
        $collectionFactory->method('create')->willReturn($collection);

        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->method('fetchAll')->willReturn([['offer_id' => '4', 'expires_at' => '2026-03-01']]);
        $connection->expects(self::never())->method('fetchOne');
        $connection->expects(self::never())->method('insert');

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $this->makeCron($config, $collectionFactory, $resourceConnection)->execute();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteRemindsAgainAfterTheOfferWasExtended(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isOfferReminderEnabled')->willReturn(true);
        $config->method('getOfferLeadDays')->willReturn(2);

        $offer = $this->createStub(Offer::class);
        $offer->method('getEntityId')->willReturn(4);
        $offer->method('getCustomerId')->willReturn(5);
        $offer->method('getExpiresAt')->willReturn('2026-03-08');

        $collection = $this->createStub(Collection::class);
        $collection->method('getSelect')->willReturn($this->createStub(Select::class));
        $collection->method('getIterator')->willReturn(new \ArrayIterator([$offer]));
        $collectionFactory = $this->createStub(CollectionFactory::class);
        $collectionFactory->method('create')->willReturn($collection);

        $select = $this->createMock(Select::class);
        $select->method('from')->willReturnSelf();
        $conditions = [];
        $select->method('where')->willReturnCallback(
            function (string $condition, mixed $value) use (&$conditions, $select): Select {
                $conditions[$condition] = $value;

                return $select;
            }
        );
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->method('fetchAll')->willReturn([['offer_id' => '4', 'expires_at' => '2026-03-01']]);
        $connection->method('fetchOne')->willReturnCallback(
            fn ($query) => is_string($query) && str_contains($query, 'GET_LOCK') ? 1 : 0
        );
        $connection->expects(self::once())->method('insert')->with(
            'ordo_offer_reminder_log',
            self::callback(fn (array $row): bool => $row['offer_id'] === 4 && $row['expires_at'] === '2026-03-08')
        );

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $this->makeCron($config, $collectionFactory, $resourceConnection)->execute();

        self::assertSame('2026-03-08', $conditions['expires_at = ?']);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteSkipsEveryOfferAlreadyRemindedForItsDateAndSendsTheRest(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isOfferReminderEnabled')->willReturn(true);
        $config->method('getOfferLeadDays')->willReturn(2);

        $offers = [];
        foreach ([4, 6, 8] as $offerId) {
            $offer = $this->createStub(Offer::class);
            $offer->method('getEntityId')->willReturn($offerId);
            $offer->method('getCustomerId')->willReturn(5);
            $offer->method('getExpiresAt')->willReturn('2026-03-08');
            $offers[] = $offer;
        }
        $collection = $this->createStub(Collection::class);
        $collection->method('getSelect')->willReturn($this->makeSelect());
        $collection->method('getIterator')->willReturn(new \ArrayIterator($offers));
        $collectionFactory = $this->createStub(CollectionFactory::class);
        $collectionFactory->method('create')->willReturn($collection);

        $claimedOfferIds = [];
        $select = $this->createStub(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('where')->willReturnCallback(
            function (string $condition, mixed $value) use (&$claimedOfferIds, $select): Select {
                if ($condition === 'offer_id = ?') {
                    $claimedOfferIds[] = $value;
                }

                return $select;
            }
        );
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->method('fetchAll')->willReturn([
            ['offer_id' => '4', 'expires_at' => '2026-03-08'],
            ['offer_id' => '6', 'expires_at' => '2026-03-08'],
            ['offer_id' => '8', 'expires_at' => '2026-03-01'],
        ]);
        $connection->method('fetchOne')->willReturnCallback(
            fn ($query) => is_string($query) && str_contains($query, 'GET_LOCK') ? 1 : 0
        );
        $connection->expects(self::once())->method('insert')->with(
            'ordo_offer_reminder_log',
            self::callback(fn (array $row): bool => $row['offer_id'] === 8)
        );

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $this->makeCron($config, $collectionFactory, $resourceConnection)->execute();

        self::assertSame([8], $claimedOfferIds);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteLogsErrorWhenSendingReminderThrows(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isOfferReminderEnabled')->willReturn(true);
        $config->method('getOfferLeadDays')->willReturn(2);

        $offer = $this->createStub(Offer::class);
        $offer->method('getEntityId')->willReturn(4);
        $offer->method('getCustomerId')->willReturn(5);

        $collection = $this->createStub(Collection::class);
        $collection->method('getSelect')->willReturn($this->createStub(Select::class));
        $collection->method('addExpiringOnFilter');
        $collection->method('getIterator')->willReturn(new \ArrayIterator([$offer]));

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

        (new SendOfferExpiryReminders(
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
            $this->createStub(RunTimeBudget::class),
            $this->makeStoreSettingGroups(),
            $this->makeCustomerStoreFilter()
        ))->execute();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteSkipsOfferWhenCustomerMissingFromBatchLookup(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isOfferReminderEnabled')->willReturn(true);
        $config->method('getOfferLeadDays')->willReturn(2);

        $offer = $this->createStub(Offer::class);
        $offer->method('getEntityId')->willReturn(4);
        $offer->method('getCustomerId')->willReturn(5);

        $collection = $this->createStub(Collection::class);
        $collection->method('getSelect')->willReturn($this->createStub(Select::class));
        $collection->method('addExpiringOnFilter');
        $collection->method('getIterator')->willReturn(new \ArrayIterator([$offer]));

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
        $logger->expects(self::once())->method('info')->with(self::stringContains('0 offer expiry reminders'));

        (new SendOfferExpiryReminders(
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
    ): SendOfferExpiryReminders {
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
        $transportBuilder->method('setTemplateVars')->willReturnCallback(
            function (array $vars) use ($transportBuilder): TransportBuilder {
                $this->sentVars = $vars;

                return $transportBuilder;
            }
        );
        $transportBuilder->method('setFromByScope')->willReturnSelf();
        $transportBuilder->method('addTo')->willReturnSelf();
        $transportBuilder->method('getTransport')->willReturn($this->createStub(TransportInterface::class));

        $salesRepEmailContext = $this->createStub(SalesRepEmailContext::class);
        $salesRepEmailContext->method('getForLoadedCustomer')->willReturn(['sender_name' => 'Ann']);

        return new SendOfferExpiryReminders(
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
            $this->createStub(RunTimeBudget::class),
            $this->makeStoreSettingGroups(),
            $this->makeCustomerStoreFilter()
        );
    }
}
