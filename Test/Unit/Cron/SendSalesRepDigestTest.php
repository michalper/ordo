<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Cron;

use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Customer\Api\Data\CustomerSearchResultsInterface;
use Magento\Framework\Api\AttributeInterface;
use Magento\Framework\Api\SearchCriteria;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Mail\Template\TransportBuilder;
use Magento\Framework\Mail\TransportInterface;
use Magento\Framework\Translate\Inline\StateInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Ordo\Automation\Cron\SendSalesRepDigest;
use Ordo\Automation\Cron\TagChurnRiskCustomers;
use Ordo\Automation\Cron\TagInactiveCustomers;
use Ordo\Automation\Cron\TagReorderCycleAtRiskCustomers;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\CustomerMapBuilder;
use Ordo\Automation\Model\Cron\ReminderEmailSender;
use Ordo\Automation\Model\Email\PendingMessageIdHolder;
use Ordo\Automation\Model\CustomerTagManager;
use Ordo\Automation\Setup\Patch\Data\AddSalesRepAttributes;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Ordo\Automation\Model\Cron\CronRunLogger;
use Ordo\Automation\Model\TestMode\SendTestMode;
use Psr\Log\LoggerInterface;
use Ordo\Automation\Test\Unit\Cron\MakesCronRunLoggerTrait;

class SendSalesRepDigestTest extends TestCase
{
    use MakesCronRunLoggerTrait;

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

    private function makeEmailSender(TransportBuilder $transportBuilder, StoreManagerInterface $storeManager): ReminderEmailSender
    {
        return new ReminderEmailSender(
            $transportBuilder,
            $storeManager,
            $this->createStub(StateInterface::class),
            new PendingMessageIdHolder(),
            new SendTestMode($this->createStub(Config::class), $this->createStub(LoggerInterface::class))
        );
    }

    public function testExecuteSkipsWhenDigestDisabled(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isSalesRepDigestEnabled')->willReturn(false);

        $tagManager = $this->createMock(CustomerTagManager::class);
        $tagManager->expects(self::never())->method('getCustomerIdsWithTag');

        (new SendSalesRepDigest(
            $config,
            $tagManager,
            $this->makeCustomerMapBuilder([]),
            $this->makeEmailSender(
                $this->createStub(TransportBuilder::class),
                $this->createStub(StoreManagerInterface::class)
            ),
            $this->makeCronRunLogger($this->createStub(LoggerInterface::class))
        ))->execute();
    }

    public function testExecuteLogsZeroSentWhenNoInactiveCustomers(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isSalesRepDigestEnabled')->willReturn(true);

        $tagManager = $this->createStub(CustomerTagManager::class);
        $tagManager->method('getCustomerIdsWithTag')->willReturn([]);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')->with(self::stringContains('0 sales rep digests'));

        (new SendSalesRepDigest(
            $config,
            $tagManager,
            $this->makeCustomerMapBuilder([]),
            $this->makeEmailSender(
                $this->createStub(TransportBuilder::class),
                $this->createStub(StoreManagerInterface::class)
            ),
            $this->makeCronRunLogger($logger)
        ))->execute();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteGroupsByRepAndSendsOneDigest(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isSalesRepDigestEnabled')->willReturn(true);

        $tagManager = $this->createMock(CustomerTagManager::class);
        $tagManager->method('getCustomerIdsWithTag')->willReturnMap([
            [TagInactiveCustomers::TAG_INACTIVE, [5, 6]],
            [TagReorderCycleAtRiskCustomers::TAG_REORDER_AT_RISK, []],
            [TagChurnRiskCustomers::TAG_CHURN_RISK, []],
        ]);

        $repAttr = $this->createStub(AttributeInterface::class);
        $repAttr->method('getValue')->willReturn('rep@example.com');

        $customer5 = $this->createMock(CustomerInterface::class);
        $customer5->method('getCustomAttribute')
            ->willReturnMap([[AddSalesRepAttributes::ATTRIBUTE_REP_EMAIL, $repAttr]]);
        $customer5->method('getFirstname')->willReturn('Jan');
        $customer5->method('getLastname')->willReturn('Kowalski');

        $customer6 = $this->createMock(CustomerInterface::class);
        $customer6->method('getCustomAttribute')
            ->willReturnMap([[AddSalesRepAttributes::ATTRIBUTE_REP_EMAIL, null]]);
        $customer6->method('getId')->willReturn(6);

        $customer5->method('getId')->willReturn(5);

        $customerMapBuilder = $this->makeCustomerMapBuilder([$customer5, $customer6]);

        $store = $this->createStub(Store::class);
        $store->method('getId')->willReturn(1);
        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);

        $transportBuilder = $this->createMock(TransportBuilder::class);
        $transportBuilder->method('setTemplateIdentifier')->willReturnSelf();
        $transportBuilder->method('setTemplateOptions')->willReturnSelf();
        // Each entry must be ['name' => ...], not a plain string - Magento's own {{for}} email
        // template directive silently skips loop items that aren't an array/DataObject
        // (ForDirective::getLoopReplacementText()), so a plain string[] here would render as an
        // empty <ul> in production despite customer_count being correct. See the class doc on
        // groupInactiveCustomersByRep().
        $transportBuilder->expects(self::once())->method('setTemplateVars')
            ->with(self::callback(function (array $vars): bool {
                self::assertSame(1, $vars['customer_count']);
                self::assertSame([['name' => 'Jan Kowalski (#5)']], $vars['customer_names']);
                self::assertTrue($vars['has_inactive']);
                self::assertSame(0, $vars['at_risk_count']);
                self::assertSame([], $vars['at_risk_customer_names']);
                self::assertFalse($vars['has_at_risk']);
                self::assertSame(0, $vars['churn_risk_count']);
                self::assertSame([], $vars['churn_risk_customer_names']);
                self::assertFalse($vars['has_churn_risk']);
                self::assertSame(1, $vars['total_count']);
                return true;
            }))
            ->willReturnSelf();
        $transportBuilder->method('setFromByScope')->willReturnSelf();
        $transportBuilder->expects(self::once())->method('addTo')->with('rep@example.com', '')->willReturnSelf();

        $transport = $this->createMock(TransportInterface::class);
        $transport->expects(self::once())->method('sendMessage');
        $transportBuilder->method('getTransport')->willReturn($transport);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')->with(self::stringContains('1 sales rep digests'));

        (new SendSalesRepDigest(
            $config,
            $tagManager,
            $customerMapBuilder,
            $this->makeEmailSender($transportBuilder, $storeManager),
            $this->makeCronRunLogger($logger)
        ))->execute();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteSendsADigestForAtRiskOnlyCustomersToo(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isSalesRepDigestEnabled')->willReturn(true);

        $tagManager = $this->createMock(CustomerTagManager::class);
        $tagManager->method('getCustomerIdsWithTag')->willReturnMap([
            [TagInactiveCustomers::TAG_INACTIVE, []],
            [TagReorderCycleAtRiskCustomers::TAG_REORDER_AT_RISK, [7]],
            [TagChurnRiskCustomers::TAG_CHURN_RISK, []],
        ]);

        $repAttr = $this->createStub(AttributeInterface::class);
        $repAttr->method('getValue')->willReturn('rep@example.com');

        $customer7 = $this->createStub(CustomerInterface::class);
        $customer7->method('getCustomAttribute')->willReturn($repAttr);
        $customer7->method('getFirstname')->willReturn('Anna');
        $customer7->method('getLastname')->willReturn('Nowak');
        $customer7->method('getId')->willReturn(7);

        $customerMapBuilder = $this->makeCustomerMapBuilder([$customer7]);

        $store = $this->createStub(Store::class);
        $store->method('getId')->willReturn(1);
        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);

        $transportBuilder = $this->createMock(TransportBuilder::class);
        $transportBuilder->method('setTemplateIdentifier')->willReturnSelf();
        $transportBuilder->method('setTemplateOptions')->willReturnSelf();
        $transportBuilder->expects(self::once())->method('setTemplateVars')
            ->with(self::callback(function (array $vars): bool {
                self::assertSame(0, $vars['customer_count']);
                self::assertSame([], $vars['customer_names']);
                self::assertFalse($vars['has_inactive']);
                self::assertSame(1, $vars['at_risk_count']);
                self::assertSame([['name' => 'Anna Nowak (#7)']], $vars['at_risk_customer_names']);
                self::assertTrue($vars['has_at_risk']);
                self::assertSame(0, $vars['churn_risk_count']);
                self::assertSame([], $vars['churn_risk_customer_names']);
                self::assertFalse($vars['has_churn_risk']);
                self::assertSame(1, $vars['total_count']);
                return true;
            }))
            ->willReturnSelf();
        $transportBuilder->method('setFromByScope')->willReturnSelf();
        $transportBuilder->expects(self::once())->method('addTo')->with('rep@example.com', '')->willReturnSelf();

        $transport = $this->createMock(TransportInterface::class);
        $transport->expects(self::once())->method('sendMessage');
        $transportBuilder->method('getTransport')->willReturn($transport);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')->with(self::stringContains('1 sales rep digests'));

        (new SendSalesRepDigest(
            $config,
            $tagManager,
            $customerMapBuilder,
            $this->makeEmailSender($transportBuilder, $storeManager),
            $this->makeCronRunLogger($logger)
        ))->execute();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteSendsADigestForChurnRiskOnlyCustomersToo(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isSalesRepDigestEnabled')->willReturn(true);

        $tagManager = $this->createMock(CustomerTagManager::class);
        $tagManager->method('getCustomerIdsWithTag')->willReturnMap([
            [TagInactiveCustomers::TAG_INACTIVE, []],
            [TagReorderCycleAtRiskCustomers::TAG_REORDER_AT_RISK, []],
            [TagChurnRiskCustomers::TAG_CHURN_RISK, [8]],
        ]);

        $repAttr = $this->createStub(AttributeInterface::class);
        $repAttr->method('getValue')->willReturn('rep@example.com');

        $customer8 = $this->createStub(CustomerInterface::class);
        $customer8->method('getCustomAttribute')->willReturn($repAttr);
        $customer8->method('getFirstname')->willReturn('Piotr');
        $customer8->method('getLastname')->willReturn('Wisniewski');
        $customer8->method('getId')->willReturn(8);

        $customerMapBuilder = $this->makeCustomerMapBuilder([$customer8]);

        $store = $this->createStub(Store::class);
        $store->method('getId')->willReturn(1);
        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);

        $transportBuilder = $this->createMock(TransportBuilder::class);
        $transportBuilder->method('setTemplateIdentifier')->willReturnSelf();
        $transportBuilder->method('setTemplateOptions')->willReturnSelf();
        $transportBuilder->expects(self::once())->method('setTemplateVars')
            ->with(self::callback(function (array $vars): bool {
                self::assertSame(0, $vars['customer_count']);
                self::assertFalse($vars['has_inactive']);
                self::assertSame(0, $vars['at_risk_count']);
                self::assertFalse($vars['has_at_risk']);
                self::assertSame(1, $vars['churn_risk_count']);
                self::assertSame([['name' => 'Piotr Wisniewski (#8)']], $vars['churn_risk_customer_names']);
                self::assertTrue($vars['has_churn_risk']);
                self::assertSame(1, $vars['total_count']);
                return true;
            }))
            ->willReturnSelf();
        $transportBuilder->method('setFromByScope')->willReturnSelf();
        $transportBuilder->expects(self::once())->method('addTo')->with('rep@example.com', '')->willReturnSelf();

        $transport = $this->createMock(TransportInterface::class);
        $transport->expects(self::once())->method('sendMessage');
        $transportBuilder->method('getTransport')->willReturn($transport);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')->with(self::stringContains('1 sales rep digests'));

        (new SendSalesRepDigest(
            $config,
            $tagManager,
            $customerMapBuilder,
            $this->makeEmailSender($transportBuilder, $storeManager),
            $this->makeCronRunLogger($logger)
        ))->execute();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteSkipsCustomerMissingFromBatchLookup(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isSalesRepDigestEnabled')->willReturn(true);

        $tagManager = $this->createMock(CustomerTagManager::class);
        $tagManager->method('getCustomerIdsWithTag')->willReturn([5]);

        $customerMapBuilder = $this->makeCustomerMapBuilder([]);

        $transportBuilder = $this->createMock(TransportBuilder::class);
        $transportBuilder->expects(self::never())->method('getTransport');

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')->with(self::stringContains('0 sales rep digests'));

        (new SendSalesRepDigest(
            $config,
            $tagManager,
            $customerMapBuilder,
            $this->makeEmailSender($transportBuilder, $this->createStub(StoreManagerInterface::class)),
            $this->makeCronRunLogger($logger)
        ))->execute();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteLogsErrorWhenSendingDigestThrows(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isSalesRepDigestEnabled')->willReturn(true);

        $tagManager = $this->createMock(CustomerTagManager::class);
        $tagManager->method('getCustomerIdsWithTag')->willReturn([5]);

        $repAttr = $this->createStub(AttributeInterface::class);
        $repAttr->method('getValue')->willReturn('rep@example.com');

        $customer = $this->createStub(CustomerInterface::class);
        $customer->method('getCustomAttribute')->willReturn($repAttr);
        $customer->method('getFirstname')->willReturn('Jan');
        $customer->method('getLastname')->willReturn('Kowalski');
        $customer->method('getId')->willReturn(5);

        $customerMapBuilder = $this->makeCustomerMapBuilder([$customer]);

        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getStore')->willThrowException(new \RuntimeException('no store'));

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error');

        (new SendSalesRepDigest(
            $config,
            $tagManager,
            $customerMapBuilder,
            $this->makeEmailSender($this->createStub(TransportBuilder::class), $storeManager),
            $this->makeCronRunLogger($logger)
        ))->execute();
    }
}
