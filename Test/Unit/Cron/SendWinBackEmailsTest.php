<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Cron;

use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Customer\Api\Data\CustomerSearchResultsInterface;
use Magento\Framework\Api\SearchCriteria;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Mail\Template\TransportBuilder;
use Magento\Framework\Mail\TransportInterface;
use Magento\Framework\Translate\Inline\StateInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Ordo\Automation\Cron\SendWinBackEmails;
use Ordo\Automation\Cron\TagInactiveCustomers;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\ConsentChannel;
use Ordo\Automation\Model\ConsentManager;
use Ordo\Automation\Model\ConsentTopic;
use Ordo\Automation\Model\CustomerMapBuilder;
use Ordo\Automation\Model\CustomerStoreResolver;
use Ordo\Automation\Model\Cron\ReminderEmailSender;
use Ordo\Automation\Model\Cron\RunTimeBudget;
use Ordo\Automation\Model\Email\PendingMessageIdHolder;
use Ordo\Automation\Model\CustomerTagManager;
use Ordo\Automation\Model\TriggerOutcomeLogger;
use Ordo\Automation\Model\Cron\CronRunLogger;
use Ordo\Automation\Model\TestMode\SendTestMode;
use Psr\Log\LoggerInterface;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use Ordo\Automation\Test\Unit\Cron\MakesCronRunLoggerTrait;

class SendWinBackEmailsTest extends TestCase
{
    use MakesCronRunLoggerTrait;
    use MakesStoreSettingGroupsTrait;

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

    private function makeEmailSender(TransportBuilder $transportBuilder): ReminderEmailSender
    {
        $store = $this->createStub(Store::class);
        $store->method('getId')->willReturn(1);
        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);

        return new ReminderEmailSender(
            $transportBuilder,
            $storeManager,
            $this->createStub(StateInterface::class),
            new PendingMessageIdHolder(),
            new SendTestMode($this->createStub(Config::class), $this->createStub(LoggerInterface::class))
        );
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

    private function makeRunTimeBudget(bool ...$pastPerCheck): RunTimeBudget
    {
        $budget = $this->createStub(RunTimeBudget::class);
        $budget->method('deadline')->willReturn(1000);
        // The listed answers in order, then out of time for good (a real deadline never un-passes).
        $neverPast = $pastPerCheck === [];
        $budget->method('isPast')->willReturnCallback(static function () use (&$pastPerCheck, $neverPast): bool {
            return $neverPast ? false : (array_shift($pastPerCheck) ?? true);
        });

        return $budget;
    }

    private function makeWorkingTransportBuilder(): TransportBuilder
    {
        $transportBuilder = $this->createStub(TransportBuilder::class);
        $transportBuilder->method('setTemplateIdentifier')->willReturnSelf();
        $transportBuilder->method('setTemplateOptions')->willReturnSelf();
        $transportBuilder->method('setTemplateVars')->willReturnSelf();
        $transportBuilder->method('setFromByScope')->willReturnSelf();
        $transportBuilder->method('addTo')->willReturnSelf();
        $transportBuilder->method('getTransport')->willReturn($this->createStub(TransportInterface::class));

        return $transportBuilder;
    }

    public function testExecuteSkipsWhenDisabled(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isLifecycleEmailsEnabled')->willReturn(false);

        $tagManager = $this->createMock(CustomerTagManager::class);
        $tagManager->expects(self::never())->method('getCustomerIdsWithTag');

        $this->makeCron($config, $tagManager)->execute();
    }

    public function testExecuteLogsZeroSentWhenNoInactiveCustomers(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isLifecycleEmailsEnabled')->willReturn(true);

        $tagManager = $this->createStub(CustomerTagManager::class);
        $tagManager->method('getCustomerIdsWithTag')->willReturn([]);

        $customerMapBuilder = $this->makeCustomerMapBuilder([]);
        $emailSender = $this->makeEmailSender($this->createStub(TransportBuilder::class));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')->with(self::stringContains('0 win-back emails'));

        (new SendWinBackEmails(
            $config,
            $tagManager,
            $customerMapBuilder,
            $emailSender,
            $this->makeConsentManager(),
            $this->createStub(TriggerOutcomeLogger::class),
            $this->makeCronRunLogger($logger),
            $this->makeCustomerStoreResolver(),
            $this->makeRunTimeBudget(),
            $this->makeStoreSettingGroups(),
            $this->makeCustomerStoreFilter()
        ))->execute();
    }

    public function testExecuteSkipsCustomerAlreadySent(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isLifecycleEmailsEnabled')->willReturn(true);

        $tagManager = $this->createMock(CustomerTagManager::class);
        $tagManager->method('getCustomerIdsWithTag')->willReturnMap([[TagInactiveCustomers::TAG_INACTIVE, [5]]]);
        $tagManager->method('getCustomerIdsWithTagFromSet')->willReturn([5]);
        $tagManager->expects(self::never())->method('addTagIfAbsent');

        $this->makeCron($config, $tagManager)->execute();
    }

    /**
     * Performance: customers who already got their win-back email are dropped BEFORE the customer
     * records are loaded, so the (expensive, full-record) batch load and the consent lookup only
     * ever see the customers who can still be emailed.
     */
    public function testExecuteLoadsOnlyCustomersNotAlreadySent(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isLifecycleEmailsEnabled')->willReturn(true);

        $tagManager = $this->createMock(CustomerTagManager::class);
        $tagManager->method('getCustomerIdsWithTag')->willReturn([5, 7, 9]);
        $tagManager->expects(self::once())->method('getCustomerIdsWithTagFromSet')
            ->with([5, 7, 9], SendWinBackEmails::TAG_WIN_BACK_SENT)->willReturn([5]);
        $tagManager->expects(self::exactly(2))->method('addTagIfAbsent')->willReturnCallback(
            static function (int $customerId, string $tag): bool {
                self::assertContains($customerId, [7, 9]);
                self::assertSame(SendWinBackEmails::TAG_WIN_BACK_SENT, $tag);
                return true;
            }
        );

        $customers = [];
        foreach ([7, 9] as $customerId) {
            $customer = $this->createStub(CustomerInterface::class);
            $customer->method('getFirstname')->willReturn('Jan');
            $customer->method('getEmail')->willReturn('jan' . $customerId . '@example.com');
            $customers[$customerId] = $customer;
        }

        $customerMapBuilder = $this->createMock(CustomerMapBuilder::class);
        $customerMapBuilder->expects(self::once())->method('build')->with([7, 9])->willReturn($customers);

        $consentManager = $this->createMock(ConsentManager::class);
        $consentManager->expects(self::once())->method('hasTopicConsentForCustomers')
            ->with([7, 9], ConsentChannel::Email, ConsentTopic::Promotional)
            ->willReturn([7 => true, 9 => true]);

        (new SendWinBackEmails(
            $config,
            $tagManager,
            $customerMapBuilder,
            $this->makeEmailSender($this->makeWorkingTransportBuilder()),
            $consentManager,
            $this->createStub(TriggerOutcomeLogger::class),
            $this->makeCronRunLogger($this->createStub(LoggerInterface::class)),
            $this->makeCustomerStoreResolver(),
            $this->makeRunTimeBudget(),
            $this->makeStoreSettingGroups(),
            $this->makeCustomerStoreFilter()
        ))->execute();
    }

    public function testExecuteSendsAndTagsCustomer(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isLifecycleEmailsEnabled')->willReturn(true);

        $tagManager = $this->createMock(CustomerTagManager::class);
        $tagManager->method('getCustomerIdsWithTag')->willReturn([5]);
        $tagManager->method('getCustomerIdsWithTagFromSet')->willReturn([]);
        $tagManager->expects(self::once())->method('addTagIfAbsent')
            ->with(5, SendWinBackEmails::TAG_WIN_BACK_SENT)->willReturn(true);

        $this->makeCron($config, $tagManager)->execute();
    }

    /**
     * Regression test for a real consent-bypass bug a code audit found: this cron used to have no
     * ConsentManager check at all, so a customer who opted out of email via the GDPR admin screen
     * still received this marketing email.
     */
    public function testExecuteSkipsCustomerWhoWithdrewEmailConsent(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isLifecycleEmailsEnabled')->willReturn(true);

        $tagManager = $this->createMock(CustomerTagManager::class);
        $tagManager->method('getCustomerIdsWithTag')->willReturn([5]);
        $tagManager->method('getCustomerIdsWithTagFromSet')->willReturn([]);
        $tagManager->expects(self::never())->method('addTagIfAbsent');

        $customer = $this->createStub(CustomerInterface::class);
        $customer->method('getId')->willReturn(5);
        $customerMapBuilder = $this->makeCustomerMapBuilder([$customer]);

        $consentManager = $this->createMock(ConsentManager::class);
        $consentManager->expects(self::once())->method('hasTopicConsentForCustomers')
            ->with([5], ConsentChannel::Email, ConsentTopic::Promotional)->willReturn([5 => false]);

        $transportBuilder = $this->createMock(TransportBuilder::class);
        $transportBuilder->expects(self::never())->method('setTemplateIdentifier');

        (new SendWinBackEmails(
            $config,
            $tagManager,
            $customerMapBuilder,
            $this->makeEmailSender($transportBuilder),
            $consentManager,
            $this->createStub(TriggerOutcomeLogger::class),
            $this->makeCronRunLogger($this->createStub(LoggerInterface::class)),
            $this->makeCustomerStoreResolver(),
            $this->makeRunTimeBudget(),
            $this->makeStoreSettingGroups(),
            $this->makeCustomerStoreFilter()
        ))->execute();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteLogsErrorWhenSendingThrows(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isLifecycleEmailsEnabled')->willReturn(true);

        $tagManager = $this->createMock(CustomerTagManager::class);
        $tagManager->method('getCustomerIdsWithTag')->willReturn([5]);
        $tagManager->method('getCustomerIdsWithTagFromSet')->willReturn([]);
        // Claimed (tagged) BEFORE the send attempt, then rolled back since the send fails - see
        // SendWinBackEmails' own "claim before sending" comment.
        $tagManager->expects(self::once())->method('addTagIfAbsent')
            ->with(5, SendWinBackEmails::TAG_WIN_BACK_SENT)->willReturn(true);
        $tagManager->expects(self::once())->method('removeTag')->with(5, SendWinBackEmails::TAG_WIN_BACK_SENT);

        $customer = $this->createStub(CustomerInterface::class);
        $customer->method('getId')->willReturn(5);
        $customerMapBuilder = $this->makeCustomerMapBuilder([$customer]);

        $transportBuilder = $this->createStub(TransportBuilder::class);
        $transportBuilder->method('setTemplateIdentifier')->willThrowException(new \RuntimeException('send failed'));

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error');

        (new SendWinBackEmails(
            $config,
            $tagManager,
            $customerMapBuilder,
            $this->makeEmailSender($transportBuilder),
            $this->makeConsentManager(),
            $this->createStub(TriggerOutcomeLogger::class),
            $this->makeCronRunLogger($logger),
            $this->makeCustomerStoreResolver(),
            $this->makeRunTimeBudget(),
            $this->makeStoreSettingGroups(),
            $this->makeCustomerStoreFilter()
        ))->execute();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteSkipsCustomerMissingFromBatchLookup(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isLifecycleEmailsEnabled')->willReturn(true);

        $tagManager = $this->createMock(CustomerTagManager::class);
        $tagManager->method('getCustomerIdsWithTag')->willReturn([5]);
        $tagManager->method('getCustomerIdsWithTagFromSet')->willReturn([]);
        $tagManager->expects(self::never())->method('addTagIfAbsent');

        $customerMapBuilder = $this->makeCustomerMapBuilder([]);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('error');

        (new SendWinBackEmails(
            $config,
            $tagManager,
            $customerMapBuilder,
            $this->makeEmailSender($this->createStub(TransportBuilder::class)),
            $this->makeConsentManager(),
            $this->createStub(TriggerOutcomeLogger::class),
            $this->makeCronRunLogger($logger),
            $this->makeCustomerStoreResolver(),
            $this->makeRunTimeBudget(),
            $this->makeStoreSettingGroups(),
            $this->makeCustomerStoreFilter()
        ))->execute();
    }

    /**
     * Regression: addTagIfAbsent() returning false means another process (or an overlapping run
     * of this same cron) already claimed this customer concurrently - this cron must not then
     * send anyway, which would double-send the email.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteSkipsCustomerWhoLostTheClaimRace(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isLifecycleEmailsEnabled')->willReturn(true);

        $tagManager = $this->createMock(CustomerTagManager::class);
        $tagManager->method('getCustomerIdsWithTag')->willReturn([5]);
        $tagManager->method('getCustomerIdsWithTagFromSet')->willReturn([]);
        $tagManager->expects(self::once())->method('addTagIfAbsent')
            ->with(5, SendWinBackEmails::TAG_WIN_BACK_SENT)->willReturn(false);
        $tagManager->expects(self::never())->method('removeTag');

        $customer = $this->createStub(CustomerInterface::class);
        $customer->method('getId')->willReturn(5);

        $transportBuilder = $this->createMock(TransportBuilder::class);
        $transportBuilder->expects(self::never())->method('setTemplateIdentifier');

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('error');

        (new SendWinBackEmails(
            $config,
            $tagManager,
            $this->makeCustomerMapBuilder([$customer]),
            $this->makeEmailSender($transportBuilder),
            $this->makeConsentManager(),
            $this->createStub(TriggerOutcomeLogger::class),
            $this->makeCronRunLogger($logger),
            $this->makeCustomerStoreResolver(),
            $this->makeRunTimeBudget(),
            $this->makeStoreSettingGroups(),
            $this->makeCustomerStoreFilter()
        ))->execute();
    }

    private function makeCron(Config $config, CustomerTagManager $tagManager): SendWinBackEmails
    {
        $customer = $this->createStub(CustomerInterface::class);
        $customer->method('getId')->willReturn(5);
        $customer->method('getFirstname')->willReturn('Jan');
        $customer->method('getEmail')->willReturn('jan@example.com');

        $customerMapBuilder = $this->makeCustomerMapBuilder([$customer]);
        $emailSender = $this->makeEmailSender($this->makeWorkingTransportBuilder());

        return new SendWinBackEmails(
            $config,
            $tagManager,
            $customerMapBuilder,
            $emailSender,
            $this->makeConsentManager(),
            $this->createStub(TriggerOutcomeLogger::class),
            $this->makeCronRunLogger($this->createStub(LoggerInterface::class)),
            $this->makeCustomerStoreResolver(),
            $this->makeRunTimeBudget(),
            $this->makeStoreSettingGroups(),
            $this->makeCustomerStoreFilter()
        );
    }

    public function testLoadsAndSendsInBatchesOfFiveHundred(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isLifecycleEmailsEnabled')->willReturn(true);

        $candidates = range(1, 1001);
        $tagManager = $this->createStub(CustomerTagManager::class);
        $tagManager->method('getCustomerIdsWithTag')->willReturn($candidates);
        $tagManager->method('getCustomerIdsWithTagFromSet')->willReturn([]);
        $tagManager->method('addTagIfAbsent')->willReturn(true);

        $batches = [];
        $customerMapBuilder = $this->createMock(CustomerMapBuilder::class);
        $customerMapBuilder->expects(self::exactly(3))->method('build')->willReturnCallback(
            function (array $ids) use (&$batches): array {
                $batches[] = $ids;
                $map = [];
                foreach ($ids as $id) {
                    $customer = $this->createStub(CustomerInterface::class);
                    $customer->method('getFirstname')->willReturn('Jan');
                    $customer->method('getEmail')->willReturn('jan' . $id . '@example.com');
                    $map[$id] = $customer;
                }

                return $map;
            }
        );
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')->with(self::stringContains('sent 1001 win-back emails'));

        (new SendWinBackEmails(
            $config,
            $tagManager,
            $customerMapBuilder,
            $this->makeEmailSender($this->makeWorkingTransportBuilder()),
            $this->makeConsentManager(),
            $this->createStub(TriggerOutcomeLogger::class),
            $this->makeCronRunLogger($logger),
            $this->makeCustomerStoreResolver(),
            $this->makeRunTimeBudget(),
            $this->makeStoreSettingGroups(),
            $this->makeCustomerStoreFilter()
        ))->execute();

        self::assertSame([range(1, 500), range(501, 1000), [1001]], $batches);
    }

    public function testStopsBetweenBatchesWhenOutOfTimeAndLeavesTheRestUnclaimed(): void
    {
        // Three batches. 500 customers within the budget, then out of time: one more check and
        // the run ends, it doesn't go on to check the third batch.
        $pastAnswers = array_fill(0, 500, false);
        $budget = $this->createMock(RunTimeBudget::class);
        $budget->method('deadline')->willReturn(1000);
        $budget->expects(self::exactly(501))->method('isPast')->willReturnCallback(
            static function () use (&$pastAnswers): bool {
                return array_shift($pastAnswers) ?? true;
            }
        );

        $config = $this->createStub(Config::class);
        $config->method('isLifecycleEmailsEnabled')->willReturn(true);

        $tagManager = $this->createMock(CustomerTagManager::class);
        $tagManager->method('getCustomerIdsWithTag')->willReturn(range(1, 1200));
        $tagManager->method('getCustomerIdsWithTagFromSet')->willReturn([]);
        $tagManager->expects(self::exactly(500))->method('addTagIfAbsent')->willReturnCallback(
            static function (int $customerId): bool {
                self::assertLessThanOrEqual(500, $customerId);

                return true;
            }
        );

        $customerMapBuilder = $this->createMock(CustomerMapBuilder::class);
        $customerMapBuilder->expects(self::once())->method('build')->with(range(1, 500))->willReturnCallback(
            function (array $ids): array {
                $map = [];
                foreach ($ids as $id) {
                    $customer = $this->createStub(CustomerInterface::class);
                    $customer->method('getFirstname')->willReturn('Jan');
                    $customer->method('getEmail')->willReturn('c' . $id . '@example.com');
                    $map[$id] = $customer;
                }

                return $map;
            }
        );
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')
            ->with(self::stringContains('sent 500 win-back emails, continuing next run'));

        (new SendWinBackEmails(
            $config,
            $tagManager,
            $customerMapBuilder,
            $this->makeEmailSender($this->makeWorkingTransportBuilder()),
            $this->makeConsentManager(),
            $this->createStub(TriggerOutcomeLogger::class),
            $this->makeCronRunLogger($logger),
            $this->makeCustomerStoreResolver(),
            $budget,
            $this->makeStoreSettingGroups(),
            $this->makeCustomerStoreFilter()
        ))->execute();
    }

    public function testStopsInsideABatchWhenSendsAreSlowAndLeavesTheRestUnclaimed(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isLifecycleEmailsEnabled')->willReturn(true);

        $tagManager = $this->createMock(CustomerTagManager::class);
        $tagManager->method('getCustomerIdsWithTag')->willReturn([1, 2, 3]);
        $tagManager->method('getCustomerIdsWithTagFromSet')->willReturn([]);
        $tagManager->expects(self::once())->method('addTagIfAbsent')->with(1)->willReturn(true);

        $customers = [];
        foreach ([1, 2, 3] as $id) {
            $customer = $this->createStub(CustomerInterface::class);
            $customer->method('getFirstname')->willReturn('Jan');
            $customer->method('getId')->willReturn($id);
            $customer->method('getEmail')->willReturn('c' . $id . '@example.com');
            $customers[$id] = $customer;
        }
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')
            ->with(self::stringContains('sent 1 win-back emails, continuing next run'));

        (new SendWinBackEmails(
            $config,
            $tagManager,
            $this->makeCustomerMapBuilder(array_values($customers)),
            $this->makeEmailSender($this->makeWorkingTransportBuilder()),
            $this->makeConsentManager(),
            $this->createStub(TriggerOutcomeLogger::class),
            $this->makeCronRunLogger($logger),
            $this->makeCustomerStoreResolver(),
            // customer 1 within the budget, out of time before customer 2
            $this->makeRunTimeBudget(false, true),
            $this->makeStoreSettingGroups(),
            $this->makeCustomerStoreFilter()
        ))->execute();
    }

    public function testSendsWithTheCustomersNameAndLogsTheSend(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isLifecycleEmailsEnabled')->willReturn(true);

        $tagManager = $this->createStub(CustomerTagManager::class);
        $tagManager->method('getCustomerIdsWithTag')->willReturn([5]);
        $tagManager->method('getCustomerIdsWithTagFromSet')->willReturn([]);
        $tagManager->method('addTagIfAbsent')->willReturn(true);

        $customer = $this->createStub(CustomerInterface::class);
        $customer->method('getId')->willReturn(5);
        $customer->method('getFirstname')->willReturn('Anna');
        $customer->method('getEmail')->willReturn('anna@example.com');

        $transportBuilder = $this->createMock(TransportBuilder::class);
        foreach (['setTemplateIdentifier', 'setTemplateOptions', 'setFromByScope', 'addTo'] as $method) {
            $transportBuilder->method($method)->willReturnSelf();
        }
        $transportBuilder->expects(self::once())->method('setTemplateVars')
            ->with(self::callback(static fn (array $vars): bool => ($vars['customer_name'] ?? null) === 'Anna'))
            ->willReturnSelf();
        $transportBuilder->method('getTransport')->willReturn($this->createStub(TransportInterface::class));

        $outcomeLogger = $this->createMock(TriggerOutcomeLogger::class);
        $outcomeLogger->expects(self::once())->method('logSent')->with(TriggerOutcomeLogger::TRIGGER_WIN_BACK, 5);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')->with('Ordo_Automation: sent 1 win-back emails.');

        (new SendWinBackEmails(
            $config,
            $tagManager,
            $this->makeCustomerMapBuilder([$customer]),
            $this->makeEmailSender($transportBuilder),
            $this->makeConsentManager(),
            $outcomeLogger,
            $this->makeCronRunLogger($logger),
            $this->makeCustomerStoreResolver(),
            $this->makeRunTimeBudget(),
            $this->makeStoreSettingGroups(),
            $this->makeCustomerStoreFilter()
        ))->execute();
    }

    public function testASkippedCustomerDoesNotStopTheRestOfTheBatch(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isLifecycleEmailsEnabled')->willReturn(true);

        // 1: no customer record, 2: opted out, 3: claimed by an overlapping run,
        // 4: no consent answer at all (treated as allowed, same as before), 5: plain send.
        $tagManager = $this->createStub(CustomerTagManager::class);
        $tagManager->method('getCustomerIdsWithTag')->willReturn([1, 2, 3, 4, 5]);
        $tagManager->method('getCustomerIdsWithTagFromSet')->willReturn([]);
        $tagManager->method('addTagIfAbsent')->willReturnCallback(static fn (int $id): bool => $id !== 3);

        $customers = [];
        foreach ([2, 3, 4, 5] as $id) {
            $customer = $this->createStub(CustomerInterface::class);
            $customer->method('getId')->willReturn($id);
            $customer->method('getFirstname')->willReturn('Jan');
            $customer->method('getEmail')->willReturn('c' . $id . '@example.com');
            $customers[] = $customer;
        }
        $consentManager = $this->createStub(ConsentManager::class);
        $consentManager->method('hasTopicConsentForCustomers')->willReturn([1 => true, 2 => false, 3 => true, 5 => true]);

        $sentTo = [];
        $outcomeLogger = $this->createStub(TriggerOutcomeLogger::class);
        $outcomeLogger->method('logSent')->willReturnCallback(
            static function (string $trigger, int $customerId) use (&$sentTo): void {
                $sentTo[] = $customerId;
            }
        );

        (new SendWinBackEmails(
            $config,
            $tagManager,
            $this->makeCustomerMapBuilder($customers),
            $this->makeEmailSender($this->makeWorkingTransportBuilder()),
            $consentManager,
            $outcomeLogger,
            $this->makeCronRunLogger($this->createStub(LoggerInterface::class)),
            $this->makeCustomerStoreResolver(),
            $this->makeRunTimeBudget(),
            $this->makeStoreSettingGroups(),
            $this->makeCustomerStoreFilter()
        ))->execute();

        self::assertSame([4, 5], $sentTo);
    }
}
