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
use Ordo\Automation\Cron\SendStalledPaymentReminders;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\ConsentChannel;
use Ordo\Automation\Model\ConsentManager;
use Ordo\Automation\Model\ConsentTopic;
use Ordo\Automation\Model\Cron\CronRunLogger;
use Ordo\Automation\Model\Cron\ReminderEmailSender;
use Ordo\Automation\Model\Cron\ReminderLogStore;
use Ordo\Automation\Model\Cron\RunTimeBudget;
use Ordo\Automation\Model\CustomerMapBuilder;
use Ordo\Automation\Model\CustomerStoreResolver;
use Ordo\Automation\Model\Email\PendingMessageIdHolder;
use Ordo\Automation\Model\TestMode\SendTestMode;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class SendStalledPaymentRemindersTest extends TestCase
{
    use MakesCronRunLoggerTrait;
    use MakesStoreSettingGroupsTrait;

    private function makeSelect(): Select
    {
        $select = $this->createStub(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('where')->willReturnSelf();
        $select->method('joinLeft')->willReturnSelf();

        return $select;
    }

    /**
     * Same reasoning as SendOfferExpiryRemindersTest's identical helper: claim() wraps the
     * count-check in GET_LOCK()/RELEASE_LOCK() - a raw SQL string first arg to fetchOne(),
     * unlike the count query's own Select object - so the shared AdapterInterface mock needs to
     * answer both distinctly.
     */
    private function stubFetchOne(AdapterInterface $connection, int $countResult): void
    {
        $connection->method('fetchOne')->willReturnCallback(
            fn ($query) => is_string($query) && str_contains($query, 'GET_LOCK') ? 1 : $countResult
        );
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

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteSkipsWhenDisabled(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isStalledPaymentReminderEnabled')->willReturn(false);

        $resourceConnection = $this->createMock(ResourceConnection::class);
        $resourceConnection->expects(self::never())->method('getConnection');

        $this->makeCron($config, $resourceConnection)->execute();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteSendsReminderForAStalledOrder(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isStalledPaymentReminderEnabled')->willReturn(true);
        $config->method('getStalledPaymentLeadHours')->willReturn(24);

        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->method('fetchAll')->willReturn([
            ['order_id' => 10, 'customer_id' => 5, 'increment_id' => '000000010'],
        ]);
        $this->stubFetchOne($connection, 0);
        $connection->expects(self::once())->method('insert');

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')
            ->with('Ordo_Automation: sent 1 stalled payment reminder(s).');

        $this->makeCron($config, $resourceConnection, $logger)->execute();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteLogsZeroSentWhenNoOrdersAreStalled(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isStalledPaymentReminderEnabled')->willReturn(true);
        $config->method('getStalledPaymentLeadHours')->willReturn(24);

        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->method('fetchAll')->willReturn([]);

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')->with(self::stringContains('0 stalled payment reminder(s)'));

        $this->makeCron($config, $resourceConnection, $logger)->execute();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteSkipsAlreadyRemindedOrder(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isStalledPaymentReminderEnabled')->willReturn(true);
        $config->method('getStalledPaymentLeadHours')->willReturn(24);

        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->method('fetchAll')->willReturn([
            ['order_id' => 10, 'customer_id' => 5, 'increment_id' => '000000010'],
        ]);
        $this->stubFetchOne($connection, 1);
        $connection->expects(self::never())->method('insert');

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $this->makeCron($config, $resourceConnection)->execute();
    }

    /**
     * Regression-shaped test, same reasoning as SendOfferExpiryReminders' identical one: a
     * consent check must actually gate the send, not just exist unreachably.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteSkipsOrderWhenCustomerWithdrewEmailConsent(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isStalledPaymentReminderEnabled')->willReturn(true);
        $config->method('getStalledPaymentLeadHours')->willReturn(24);

        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->method('fetchAll')->willReturn([
            ['order_id' => 10, 'customer_id' => 5, 'increment_id' => '000000010'],
        ]);
        $this->stubFetchOne($connection, 0);
        $connection->expects(self::never())->method('insert');

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $customer = $this->createStub(CustomerInterface::class);
        $customer->method('getId')->willReturn(5);
        $customerMapBuilder = $this->makeCustomerMapBuilder([$customer]);

        $consentManager = $this->createMock(ConsentManager::class);
        $consentManager->expects(self::once())->method('hasTopicConsentForCustomers')
            ->with([5], ConsentChannel::Email, ConsentTopic::AccountUpdates)
            ->willReturn([5 => false]);

        (new SendStalledPaymentReminders(
            $config,
            $resourceConnection,
            $customerMapBuilder,
            new ReminderEmailSender(
                $this->createStub(TransportBuilder::class),
                $this->createStub(StoreManagerInterface::class),
                $this->createStub(StateInterface::class),
                new PendingMessageIdHolder(),
                new SendTestMode($this->createStub(Config::class), $this->createStub(LoggerInterface::class))
            ),
            new ReminderLogStore($resourceConnection),
            $consentManager,
            $this->makeCustomerStoreResolver(),
            $this->makeCronRunLogger($this->createStub(LoggerInterface::class)),
            $this->makeBudget(),
            $this->makeStoreSettingGroups()
        ))->execute();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteLogsErrorWhenSendingReminderThrows(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isStalledPaymentReminderEnabled')->willReturn(true);
        $config->method('getStalledPaymentLeadHours')->willReturn(24);

        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->method('fetchAll')->willReturn([
            ['order_id' => 10, 'customer_id' => 5, 'increment_id' => '000000010'],
        ]);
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

        (new SendStalledPaymentReminders(
            $config,
            $resourceConnection,
            $customerMapBuilder,
            new ReminderEmailSender(
                $transportBuilder,
                $this->createStub(StoreManagerInterface::class),
                $this->createStub(StateInterface::class),
                new PendingMessageIdHolder(),
                new SendTestMode($this->createStub(Config::class), $this->createStub(LoggerInterface::class))
            ),
            new ReminderLogStore($resourceConnection),
            $this->makeConsentManager(),
            $this->makeCustomerStoreResolver(),
            $this->makeCronRunLogger($logger),
            $this->makeBudget(),
            $this->makeStoreSettingGroups()
        ))->execute();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteSkipsOrderWhenCustomerMissingFromBatchLookup(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isStalledPaymentReminderEnabled')->willReturn(true);
        $config->method('getStalledPaymentLeadHours')->willReturn(24);

        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->method('fetchAll')->willReturn([
            ['order_id' => 10, 'customer_id' => 5, 'increment_id' => '000000010'],
        ]);
        $this->stubFetchOne($connection, 0);
        $connection->expects(self::never())->method('insert');

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $customerMapBuilder = $this->makeCustomerMapBuilder([]);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('error');
        $logger->expects(self::once())->method('info')->with(self::stringContains('0 stalled payment reminder(s)'));

        (new SendStalledPaymentReminders(
            $config,
            $resourceConnection,
            $customerMapBuilder,
            new ReminderEmailSender(
                $this->createStub(TransportBuilder::class),
                $this->createStub(StoreManagerInterface::class),
                $this->createStub(StateInterface::class),
                new PendingMessageIdHolder(),
                new SendTestMode($this->createStub(Config::class), $this->createStub(LoggerInterface::class))
            ),
            new ReminderLogStore($resourceConnection),
            $this->makeConsentManager(),
            $this->makeCustomerStoreResolver(),
            $this->makeCronRunLogger($logger),
            $this->makeBudget(),
            $this->makeStoreSettingGroups()
        ))->execute();
    }

    /**
     * The query's own conditions, in order: lead time, max age (default 30 days) and the
     * not-yet-reminded anti-join.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testFetchesOnlyOrdersThatBecameDueWithinTheMaxAge(): void
    {
        [$whereCalls, $fromCalls, $joinLeftCalls] = $this->runAndCaptureSelectCalls(leadHours: 24, maxAgeDays: 30);

        self::assertSame(
            [[
                ['o' => 'sales_order'],
                ['order_id' => 'entity_id', 'customer_id' => 'customer_id', 'increment_id' => 'increment_id'],
            ]],
            $fromCalls
        );
        self::assertSame(
            [[['l' => 'ordo_stalled_payment_reminder_log'], 'l.order_id = o.entity_id', []]],
            $joinLeftCalls
        );

        self::assertSame(
            [
                'o.state = ?',
                'o.customer_id IS NOT NULL',
                'o.created_at <= ?',
                'l.entity_id IS NULL',
                'o.created_at >= ?',
            ],
            array_column($whereCalls, 0)
        );
        self::assertSame('pending_payment', $whereCalls[0][1]);
        self::assertEqualsWithDelta(time() - 24 * 3600, strtotime((string) $whereCalls[2][1]), 2);
        self::assertEqualsWithDelta(time() - 24 * 3600 - 30 * 86400, strtotime((string) $whereCalls[4][1]), 2);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testMaxAgeZeroMeansNoAgeLimit(): void
    {
        [$whereCalls] = $this->runAndCaptureSelectCalls(leadHours: 24, maxAgeDays: 0);

        self::assertNotContains('o.created_at >= ?', array_column($whereCalls, 0));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteStopsAtTheDeadlineAndSaysItContinuesNextRun(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isStalledPaymentReminderEnabled')->willReturn(true);
        $config->method('getStalledPaymentLeadHours')->willReturn(24);

        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->method('fetchAll')->willReturn([
            ['order_id' => 10, 'customer_id' => 5, 'increment_id' => '000000010'],
            ['order_id' => 11, 'customer_id' => 5, 'increment_id' => '000000011'],
            ['order_id' => 12, 'customer_id' => 5, 'increment_id' => '000000012'],
        ]);
        $this->stubFetchOne($connection, 0);
        $connection->expects(self::once())->method('insert')
            ->with('ordo_stalled_payment_reminder_log', self::callback(
                static fn (array $row): bool => $row['order_id'] === 10
            ));

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $budget = $this->createMock(RunTimeBudget::class);
        $budget->expects(self::once())->method('deadline')->with(240)->willReturn(1000);
        $budget->expects(self::exactly(2))->method('isPast')->with(1000)
            ->willReturnOnConsecutiveCalls(false, true);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')
            ->with('Ordo_Automation: sent 1 stalled payment reminder(s), continuing next run.');

        $this->makeCron($config, $resourceConnection, $logger, $budget)->execute();
    }

    /**
     * @return array{0: list<array{0: string, 1: mixed}>, 1: list<array<int, mixed>>, 2: list<array<int, mixed>>}
     *   where(), from() and joinLeft() calls, in order
     */
    private function runAndCaptureSelectCalls(int $leadHours, int $maxAgeDays): array
    {
        $config = $this->createStub(Config::class);
        $config->method('isStalledPaymentReminderEnabled')->willReturn(true);
        $config->method('getStalledPaymentLeadHours')->willReturn($leadHours);
        $config->method('getStalledPaymentMaxAgeDays')->willReturn($maxAgeDays);

        $whereCalls = [];
        $fromCalls = [];
        $joinLeftCalls = [];
        $select = $this->createStub(Select::class);
        $select->method('from')->willReturnCallback(
            function (...$args) use (&$fromCalls, $select) {
                $fromCalls[] = array_slice($args, 0, 2);

                return $select;
            }
        );
        $select->method('joinLeft')->willReturnCallback(
            function (...$args) use (&$joinLeftCalls, $select) {
                $joinLeftCalls[] = array_slice($args, 0, 3);

                return $select;
            }
        );
        $select->method('where')->willReturnCallback(
            function (string $cond, $value = null) use (&$whereCalls, $select) {
                $whereCalls[] = [$cond, $value];

                return $select;
            }
        );

        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->method('fetchAll')->willReturn([]);

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $this->makeCron($config, $resourceConnection)->execute();

        return [$whereCalls, $fromCalls, $joinLeftCalls];
    }

    private function makeBudget(): RunTimeBudget
    {
        $budget = $this->createStub(RunTimeBudget::class);
        $budget->method('isPast')->willReturn(false);

        return $budget;
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testOrdersOfEachStoreViewUseItsOwnSettings(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isStalledPaymentReminderEnabled')->willReturnCallback(
            static fn (?int $storeId): bool => $storeId !== 1
        );
        $config->method('getStalledPaymentLeadHours')->willReturnCallback(
            static fn (?int $storeId): int => $storeId === 2 ? 3 : 6
        );
        $config->method('getStalledPaymentMaxAgeDays')->willReturnCallback(
            static fn (?int $storeId): int => $storeId === 2 ? 0 : 2
        );

        $where = [];
        $select = $this->createStub(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('joinLeft')->willReturnSelf();
        $select->method('where')->willReturnCallback(
            function (string $condition, mixed $value = null) use ($select, &$where): Select {
                if (str_starts_with($condition, 'o.created_at')) {
                    $where[] = [$condition, (int) round((time() - (int) strtotime((string) $value)) / 3600)];
                } elseif ($condition === 'o.store_id IN (?)') {
                    $where[] = [$condition, $value];
                }

                return $select;
            }
        );
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->method('fetchAll')->willReturnOnConsecutiveCalls(
            [['order_id' => 100, 'customer_id' => 5, 'increment_id' => '100000001']],
            [['order_id' => 101, 'customer_id' => 5, 'increment_id' => '100000002']]
        );
        $this->stubFetchOne($connection, 0);
        $connection->expects(self::exactly(2))->method('insert');
        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnArgument(0);

        $this->makeCron($config, $resourceConnection, null, null, 1, 2, 3)->execute();

        self::assertSame(
            [
                ['o.created_at <= ?', 3],
                ['o.store_id IN (?)', [2]],
                ['o.created_at <= ?', 6],
                ['o.store_id IN (?)', [3]],
                ['o.created_at >= ?', 54],
            ],
            $where
        );
    }

    private function makeCron(
        Config $config,
        ResourceConnection $resourceConnection,
        ?LoggerInterface $logger = null,
        ?RunTimeBudget $runTimeBudget = null,
        int ...$storeIds
    ): SendStalledPaymentReminders {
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

        return new SendStalledPaymentReminders(
            $config,
            $resourceConnection,
            $customerMapBuilder,
            new ReminderEmailSender(
                $transportBuilder,
                $storeManager,
                $this->createStub(StateInterface::class),
                new PendingMessageIdHolder(),
                new SendTestMode($this->createStub(Config::class), $this->createStub(LoggerInterface::class))
            ),
            new ReminderLogStore($resourceConnection),
            $this->makeConsentManager(),
            $this->makeCustomerStoreResolver(),
            $this->makeCronRunLogger($logger ?? $this->createStub(LoggerInterface::class)),
            $runTimeBudget ?? $this->makeBudget(),
            $this->makeStoreSettingGroups(...$storeIds)
        );
    }
}
