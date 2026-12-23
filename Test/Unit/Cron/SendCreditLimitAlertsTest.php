<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Cron;

use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Customer\Api\Data\CustomerSearchResultsInterface;
use Magento\Directory\Model\Currency;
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
use Ordo\Automation\Cron\SendCreditLimitAlerts;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\ConsentChannel;
use Ordo\Automation\Model\ConsentManager;
use Ordo\Automation\Model\ConsentTopic;
use Ordo\Automation\Model\CreditLimitCalculator;
use Ordo\Automation\Model\Cron\ReminderEmailSender;
use Ordo\Automation\Model\Email\PendingMessageIdHolder;
use Ordo\Automation\Model\Cron\ReminderLogStore;
use Ordo\Automation\Model\CustomerMapBuilder;
use Ordo\Automation\Model\CustomerStoreResolver;
use Ordo\Automation\Model\SalesRepEmailContext;
use Ordo\Automation\Model\TestMode\SendTestMode;
use Ordo\Automation\Model\TriggerOutcomeLogger;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class SendCreditLimitAlertsTest extends TestCase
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
    private function stubFetchOne(AdapterInterface $connection, int $countResult): void
    {
        $connection->method('fetchOne')->willReturnCallback(
            fn ($query) => is_string($query) && str_contains($query, 'GET_LOCK') ? 1 : $countResult
        );
        // Default: nothing pre-filtered by the batch "already alerted" check
        // (fetchExistingIdGroupPairs()) - a test whose whole point is exercising that check
        // overrides this via stubFetchAll() below instead of calling this helper.
        $connection->method('fetchAll')->willReturn([]);
    }

    /**
     * Another process claimed this exact customer/band in the window between the batch
     * pre-filter (fetchExistingIdGroupPairs()) running and claim() itself being reached -
     * claim()'s own re-check under the lock is the real guard, independent of that pre-filter.
     */
    private function stubFetchOneRaceLostInsideClaim(AdapterInterface $connection): void
    {
        // GET_LOCK() succeeds, and the real count query (inside claim()) finds the row already
        // claimed - both branches return a truthy 1, so a single flat stub covers both.
        $connection->method('fetchOne')->willReturn(1);
        $connection->method('fetchAll')->willReturn([]);
    }

    /**
     * For a test whose own point is the batch "already alerted" pre-filter
     * (fetchExistingIdGroupPairs()) itself, not claim()'s own re-check.
     *
     * @param array<int, array{customer_id: int, threshold_percent: int}> $alertedPairs
     */
    private function stubFetchAll(AdapterInterface $connection, array $alertedPairs): void
    {
        $connection->method('fetchAll')->willReturn($alertedPairs);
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

    private function makeReminderLogStore(ResourceConnection $resourceConnection): ReminderLogStore
    {
        return new ReminderLogStore($resourceConnection);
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
        $config->method('isCreditLimitAlertEnabled')->willReturn(false);

        $calculator = $this->createMock(CreditLimitCalculator::class);
        $calculator->expects(self::never())->method('getCreditLimitsByCustomer');

        $this->makeCron($config, $calculator, $this->createStub(ResourceConnection::class))->execute();
    }

    /**
     * Only customers over the warning threshold get their customer record, consent and "already
     * alerted" state loaded - not every customer with a credit limit.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteLoadsOnlyCustomersOverTheThreshold(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isCreditLimitAlertEnabled')->willReturn(true);
        $config->method('getCreditLimitWarningThreshold')->willReturn(80);
        $config->method('getCreditLimitAlertCooldownDays')->willReturn(7);

        // 5: 85.0555% (warning), 6: 10%, 7: nothing owed (a 1.00 limit, so owing even 1.00 would
        // already be over it), 8: 79.99% (just under), 9: 120% (over limit).
        $calculator = $this->createMock(CreditLimitCalculator::class);
        $calculator->method('getCreditLimitsByCustomer')
            ->willReturn([5 => 1000.0, 6 => 1000.0, 7 => 1.0, 8 => 10000.0, 9 => 1000.0]);
        $calculator->expects(self::once())->method('getUsedCreditForCustomers')->with([5, 6, 7, 8, 9])
            ->willReturn([5 => 850.555, 6 => 100.0, 8 => 7999.0, 9 => 1200.0]);

        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $this->stubFetchOne($connection, 0);
        $inserted = [];
        $connection->expects(self::exactly(2))->method('insert')->willReturnCallback(
            static function (string $table, array $row) use (&$inserted): int {
                $inserted[] = [$row['customer_id'], $row['threshold_percent'], $row['utilization_percent']];

                return 1;
            }
        );

        $resourceConnection = $this->createMock(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $customers = [];
        foreach ([5, 9] as $id) {
            $customer = $this->createStub(CustomerInterface::class);
            $customer->method('getId')->willReturn($id);
            $customer->method('getFirstname')->willReturn('Jan');
            $customer->method('getEmail')->willReturn('c' . $id . '@example.com');
            $customers[$id] = $customer;
        }
        $customerMapBuilder = $this->createMock(CustomerMapBuilder::class);
        $customerMapBuilder->expects(self::once())->method('build')->with([5, 9])->willReturn($customers);

        $consentManager = $this->createMock(ConsentManager::class);
        $consentManager->expects(self::once())->method('hasTopicConsentForCustomers')
            ->with([5, 9], ConsentChannel::Email, ConsentTopic::AccountUpdates)
            ->willReturn([5 => true, 9 => true]);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')->with(self::stringContains('sent 2 credit limit alerts'));

        $store = $this->createStub(Store::class);
        $store->method('getBaseCurrency')->willReturn($this->makeCurrency());
        $salesRepEmailContext = $this->createStub(SalesRepEmailContext::class);
        $salesRepEmailContext->method('getForLoadedCustomer')->willReturn(['sales_rep_name' => 'Rep']);
        $sentAmounts = [];
        $emailSender = $this->createStub(ReminderEmailSender::class);
        $emailSender->method('getStore')->willReturn($store);
        $emailSender->method('send')->willReturnCallback(
            function (string $template, array $vars) use (&$sentAmounts): void {
                self::assertArrayHasKey('customer_name', $vars);
                self::assertSame('Rep', $vars['sales_rep_name']);
                $sentAmounts[] = $vars['used_credit'] . ' of ' . $vars['credit_limit'];
            }
        );

        (new SendCreditLimitAlerts(
            $config,
            $calculator,
            $customerMapBuilder,
            $emailSender,
            $this->makeReminderLogStore($resourceConnection),
            $salesRepEmailContext,
            $consentManager,
            $this->createStub(TriggerOutcomeLogger::class),
            $this->makeCronRunLogger($logger),
            $this->makeCustomerStoreResolver(),
            $this->makeStoreSettingGroups(),
            $this->makeCustomerStoreFilter()
        ))->execute();

        self::assertSame([[5, 80, 85.06], [9, 100, 120.0]], $inserted);
        self::assertSame(['850.55 PLN of 1000.00 PLN', '1200.00 PLN of 1000.00 PLN'], $sentAmounts);
    }

    public function testExecuteLogsZeroSentWhenNoCustomersHaveACreditLimit(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isCreditLimitAlertEnabled')->willReturn(true);
        $config->method('getCreditLimitWarningThreshold')->willReturn(80);

        $calculator = $this->createStub(CreditLimitCalculator::class);
        $calculator->method('getCreditLimitsByCustomer')->willReturn([]);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')->with(self::stringContains('0 credit limit alerts'));

        $this->makeCron($config, $calculator, $this->createStub(ResourceConnection::class), $logger)->execute();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteSkipsCustomerBelowThreshold(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isCreditLimitAlertEnabled')->willReturn(true);
        $config->method('getCreditLimitWarningThreshold')->willReturn(80);
        $config->method('getCreditLimitAlertCooldownDays')->willReturn(7);

        $calculator = $this->createMock(CreditLimitCalculator::class);
        $calculator->method('getCreditLimitsByCustomer')->willReturn([5 => 1000.0]);
        $calculator->method('getUsedCreditForCustomers')->willReturn([5 => 500.0]);

        // Below the threshold, so this customer is not a candidate: no customer record, consent
        // or "already alerted" lookup is made for them, and nothing is claimed or sent.
        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects(self::never())->method('select');
        $connection->expects(self::never())->method('fetchOne');
        $connection->expects(self::never())->method('insert');

        $resourceConnection = $this->createMock(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $this->makeCron($config, $calculator, $resourceConnection)->execute();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteSendsWarningBandAlert(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isCreditLimitAlertEnabled')->willReturn(true);
        $config->method('getCreditLimitWarningThreshold')->willReturn(80);
        $config->method('getCreditLimitAlertCooldownDays')->willReturn(7);

        $calculator = $this->createMock(CreditLimitCalculator::class);
        $calculator->method('getCreditLimitsByCustomer')->willReturn([5 => 1000.0]);
        $calculator->method('getUsedCreditForCustomers')->willReturn([5 => 850.0]);

        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $this->stubFetchOne($connection, 0);
        $connection->expects(self::once())->method('insert');

        $resourceConnection = $this->createMock(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')->with(self::stringContains('1 credit limit alerts'));

        $this->makeCron($config, $calculator, $resourceConnection, $logger)->execute();
    }

    /**
     * Regression test for a real consent-bypass bug a code audit found: this cron used to have no
     * ConsentManager check at all.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteSkipsCustomerWhoWithdrewEmailConsent(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isCreditLimitAlertEnabled')->willReturn(true);
        $config->method('getCreditLimitWarningThreshold')->willReturn(80);
        $config->method('getCreditLimitAlertCooldownDays')->willReturn(7);

        $calculator = $this->createMock(CreditLimitCalculator::class);
        $calculator->method('getCreditLimitsByCustomer')->willReturn([5 => 1000.0]);
        $calculator->method('getUsedCreditForCustomers')->willReturn([5 => 850.0]);

        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $this->stubFetchOne($connection, 0);
        $connection->expects(self::never())->method('insert');

        $resourceConnection = $this->createMock(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $customer = $this->createStub(CustomerInterface::class);
        $customer->method('getId')->willReturn(5);
        $customerMapBuilder = $this->makeCustomerMapBuilder([$customer]);

        $consentManager = $this->createMock(ConsentManager::class);
        $consentManager->expects(self::once())->method('hasTopicConsentForCustomers')->with([5], ConsentChannel::Email, ConsentTopic::AccountUpdates)->willReturn([5 => false]);

        (new SendCreditLimitAlerts(
            $config,
            $calculator,
            $customerMapBuilder,
            new ReminderEmailSender(
                $this->createStub(TransportBuilder::class),
                $this->createStub(StoreManagerInterface::class),
                $this->createStub(StateInterface::class)
            , new PendingMessageIdHolder(),
                new SendTestMode($this->createStub(Config::class), $this->createStub(LoggerInterface::class))),
            $this->makeReminderLogStore($resourceConnection),
            $this->createStub(SalesRepEmailContext::class),
            $consentManager,
            $this->createStub(TriggerOutcomeLogger::class),
            $this->makeCronRunLogger($this->createStub(LoggerInterface::class)),
            $this->makeCustomerStoreResolver(),
            $this->makeStoreSettingGroups(),
            $this->makeCustomerStoreFilter()
        ))->execute();
    }

    /**
     * Regression: the batch "already alerted" pre-filter (fetchExistingIdGroupPairs()) must skip
     * a customer/band pair it already found, before claim()/insert are ever reached.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteSkipsWhenAlertedRecently(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isCreditLimitAlertEnabled')->willReturn(true);
        $config->method('getCreditLimitWarningThreshold')->willReturn(80);
        $config->method('getCreditLimitAlertCooldownDays')->willReturn(7);

        $calculator = $this->createMock(CreditLimitCalculator::class);
        $calculator->method('getCreditLimitsByCustomer')->willReturn([5 => 1000.0]);
        $calculator->method('getUsedCreditForCustomers')->willReturn([5 => 1200.0]);

        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        // utilization 120% >= OVER_LIMIT_BAND (100), so this customer's own band is 100.
        $this->stubFetchAll($connection, [['customer_id' => 5, 'threshold_percent' => 100]]);
        $connection->expects(self::never())->method('fetchOne');
        $connection->expects(self::never())->method('insert');

        $resourceConnection = $this->createMock(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $this->makeCron($config, $calculator, $resourceConnection)->execute();
    }

    /**
     * Regression: claim() itself, not just the cheap alertedRecently() pre-check, must be the
     * real guard against a double-send - a race lost inside claim() (another process claimed
     * this customer/band between the pre-check and the lock being acquired) must still skip the
     * alert, not send it anyway.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteSkipsWhenClaimLosesTheRaceEvenThoughThePreCheckPassed(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isCreditLimitAlertEnabled')->willReturn(true);
        $config->method('getCreditLimitWarningThreshold')->willReturn(80);
        $config->method('getCreditLimitAlertCooldownDays')->willReturn(7);

        $calculator = $this->createMock(CreditLimitCalculator::class);
        $calculator->method('getCreditLimitsByCustomer')->willReturn([5 => 1000.0]);
        $calculator->method('getUsedCreditForCustomers')->willReturn([5 => 1200.0]);

        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $this->stubFetchOneRaceLostInsideClaim($connection);
        $connection->expects(self::never())->method('insert');

        $resourceConnection = $this->createMock(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $this->makeCron($config, $calculator, $resourceConnection)->execute();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteLogsErrorWhenSendingAlertThrows(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isCreditLimitAlertEnabled')->willReturn(true);
        $config->method('getCreditLimitWarningThreshold')->willReturn(80);
        $config->method('getCreditLimitAlertCooldownDays')->willReturn(7);

        $calculator = $this->createMock(CreditLimitCalculator::class);
        $calculator->method('getCreditLimitsByCustomer')->willReturn([5 => 1000.0]);
        $calculator->method('getUsedCreditForCustomers')->willReturn([5 => 850.0]);

        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $this->stubFetchOne($connection, 0);

        $resourceConnection = $this->createMock(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $customer = $this->createStub(CustomerInterface::class);
        $customer->method('getId')->willReturn(5);
        $customer->method('getFirstname')->willReturn('Jan');
        $customer->method('getEmail')->willReturn('jan@example.com');
        $customerMapBuilder = $this->makeCustomerMapBuilder([$customer]);

        $storeManager = $this->createStub(StoreManagerInterface::class);
        $transportBuilder = $this->createStub(TransportBuilder::class);
        $transportBuilder->method('setTemplateIdentifier')->willThrowException(new \RuntimeException('send failed'));
        $salesRepEmailContext = $this->createStub(SalesRepEmailContext::class);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error');

        (new SendCreditLimitAlerts(
            $config,
            $calculator,
            $customerMapBuilder,
            new ReminderEmailSender(
                $transportBuilder,
                $storeManager,
                $this->createStub(StateInterface::class),
                new PendingMessageIdHolder(),
                new SendTestMode($this->createStub(Config::class), $this->createStub(LoggerInterface::class))
            ),
            $this->makeReminderLogStore($resourceConnection),
            $salesRepEmailContext,
            $this->makeConsentManager(),
            $this->createStub(TriggerOutcomeLogger::class),
            $this->makeCronRunLogger($logger),
            $this->makeCustomerStoreResolver(),
            $this->makeStoreSettingGroups(),
            $this->makeCustomerStoreFilter()
        ))->execute();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteSkipsCustomerMissingFromBatchLookup(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isCreditLimitAlertEnabled')->willReturn(true);
        $config->method('getCreditLimitWarningThreshold')->willReturn(80);
        $config->method('getCreditLimitAlertCooldownDays')->willReturn(7);

        $calculator = $this->createMock(CreditLimitCalculator::class);
        $calculator->method('getCreditLimitsByCustomer')->willReturn([5 => 1000.0]);
        $calculator->method('getUsedCreditForCustomers')->willReturn([5 => 850.0]);

        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $this->stubFetchOne($connection, 0);
        $connection->expects(self::never())->method('insert');

        $resourceConnection = $this->createMock(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $customerMapBuilder = $this->makeCustomerMapBuilder([]);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('error');
        $logger->expects(self::once())->method('info')->with(self::stringContains('0 credit limit alerts'));

        (new SendCreditLimitAlerts(
            $config,
            $calculator,
            $customerMapBuilder,
            new ReminderEmailSender(
                $this->createStub(TransportBuilder::class),
                $this->createStub(StoreManagerInterface::class),
                $this->createStub(StateInterface::class)
            , new PendingMessageIdHolder(),
                new SendTestMode($this->createStub(Config::class), $this->createStub(LoggerInterface::class))),
            $this->makeReminderLogStore($resourceConnection),
            $this->createStub(SalesRepEmailContext::class),
            $this->makeConsentManager(),
            $this->createStub(TriggerOutcomeLogger::class),
            $this->makeCronRunLogger($logger),
            $this->makeCustomerStoreResolver(),
            $this->makeStoreSettingGroups(),
            $this->makeCustomerStoreFilter()
        ))->execute();
    }

    private function makeCron(
        Config $config,
        CreditLimitCalculator $calculator,
        ResourceConnection $resourceConnection,
        ?LoggerInterface $logger = null
    ): SendCreditLimitAlerts {
        $customer = $this->createStub(CustomerInterface::class);
        $customer->method('getId')->willReturn(5);
        $customer->method('getFirstname')->willReturn('Jan');
        $customer->method('getEmail')->willReturn('jan@example.com');

        $customerMapBuilder = $this->makeCustomerMapBuilder([$customer]);

        $store = $this->createStub(Store::class);
        $store->method('getId')->willReturn(1);
        $store->method('getBaseCurrency')->willReturn($this->makeCurrency());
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

        return new SendCreditLimitAlerts(
            $config,
            $calculator,
            $customerMapBuilder,
            new ReminderEmailSender(
                $transportBuilder,
                $storeManager,
                $this->createStub(StateInterface::class),
                new PendingMessageIdHolder(),
                new SendTestMode($this->createStub(Config::class), $this->createStub(LoggerInterface::class))
            ),
            $this->makeReminderLogStore($resourceConnection),
            $salesRepEmailContext,
            $this->makeConsentManager(),
            $this->createStub(TriggerOutcomeLogger::class),
            $this->makeCronRunLogger($logger ?? $this->createStub(LoggerInterface::class)),
            $this->makeCustomerStoreResolver(),
            $this->makeStoreSettingGroups(),
            $this->makeCustomerStoreFilter()
        );
    }

    private function makeCurrency(): Currency
    {
        $currency = $this->createStub(Currency::class);
        $currency->method('formatTxt')->willReturnCallback(fn (float $amount) => sprintf('%.2F PLN', $amount));

        return $currency;
    }
}
