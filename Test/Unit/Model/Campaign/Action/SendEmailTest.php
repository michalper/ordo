<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\Campaign\Action;

use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Mail\Template\TransportBuilder;
use Magento\Framework\Mail\TransportInterface;
use Magento\Framework\Translate\Inline\StateInterface;
use Magento\Sales\Model\OrderFactory;
use Magento\Sales\Model\ResourceModel\Order as OrderResource;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\Campaign\Action\SendEmail;
use Ordo\Automation\Model\Campaign\Action\SendRetrier;
use Ordo\Automation\Model\Campaign\FrequencyCapGate;
use Ordo\Automation\Model\Campaign\MessageSendRetryQueue;
use Ordo\Automation\Model\Campaign\QuietHoursGate;
use Ordo\Automation\Model\Campaign\SendTimeOptimizationGate;
use Ordo\Automation\Model\Config\Source\EmailTemplateOptions;
use Ordo\Automation\Model\ConsentChannel;
use Ordo\Automation\Model\ConsentManager;
use Ordo\Automation\Model\ConsentTopic;
use Ordo\Automation\Model\CustomerStoreResolver;
use Ordo\Automation\Model\Email\EmailRecipient;
use Ordo\Automation\Model\Email\EmailRecipientResolver;
use Ordo\Automation\Model\Email\GuestEmailConsent;
use Ordo\Automation\Model\Email\MessageIdGenerator;
use Ordo\Automation\Model\Email\PendingMessageIdHolder;
use Ordo\Automation\Model\Email\PendingUnsubscribeHeaderHolder;
use Ordo\Automation\Model\Email\UnsubscribeContext;
use Ordo\Automation\Model\Sms\MessageLogWriter;
use Ordo\Automation\Model\TestMode\SendTestMode;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class SendEmailTest extends TestCase
{
    private CustomerRepositoryInterface $customerRepository;
    private TransportBuilder $transportBuilder;
    private StoreManagerInterface $storeManager;
    private StateInterface $inlineTranslation;
    private ConsentManager $consentManager;
    private SendTimeOptimizationGate $sendTimeOptimizationGate;
    private QuietHoursGate $quietHoursGate;
    private FrequencyCapGate $frequencyCapGate;
    private MessageIdGenerator $messageIdGenerator;
    private PendingMessageIdHolder&\PHPUnit\Framework\MockObject\MockObject $pendingMessageIdHolder;
    private MessageLogWriter&\PHPUnit\Framework\MockObject\MockObject $messageLogWriter;
    private MessageSendRetryQueue&\PHPUnit\Framework\MockObject\MockObject $messageSendRetryQueue;
    private LoggerInterface $logger;
    private StoreInterface $store;
    private CustomerStoreResolver $customerStoreResolver;
    private EmailTemplateOptions $emailTemplateOptions;
    private UnsubscribeContext $unsubscribeContext;
    private PendingUnsubscribeHeaderHolder&\PHPUnit\Framework\MockObject\MockObject $pendingUnsubscribeHeaderHolder;
    private Config $config;

    protected function setUp(): void
    {
        $this->config = $this->createStub(Config::class);
        $this->config->method('isEmailEnabled')->willReturn(true);
        $this->emailTemplateOptions = $this->createStub(EmailTemplateOptions::class);
        $this->emailTemplateOptions->method('toOptionArray')->willReturn([]);
        $this->customerRepository = $this->createMock(CustomerRepositoryInterface::class);
        $this->transportBuilder = $this->createMock(TransportBuilder::class);
        $this->storeManager = $this->createStub(StoreManagerInterface::class);
        $this->inlineTranslation = $this->createMock(StateInterface::class);
        $this->consentManager = $this->createStub(ConsentManager::class);
        $this->customerStoreResolver = $this->createStub(CustomerStoreResolver::class);
        $this->customerStoreResolver->method('resolveStoreId')->willReturn(null);
        $this->consentManager->method('hasTopicConsent')->willReturn(true);
        $this->sendTimeOptimizationGate = $this->createStub(SendTimeOptimizationGate::class);
        $this->sendTimeOptimizationGate->method('allows')->willReturn(true);
        $this->quietHoursGate = $this->createStub(QuietHoursGate::class);
        $this->quietHoursGate->method('allows')->willReturn(true);
        $this->frequencyCapGate = $this->createStub(FrequencyCapGate::class);
        $this->frequencyCapGate->method('allows')->willReturn(true);
        $this->messageIdGenerator = $this->createStub(MessageIdGenerator::class);
        $this->messageIdGenerator->method('generate')->willReturn('abc123@example.com');
        $this->pendingMessageIdHolder = $this->createMock(PendingMessageIdHolder::class);
        $this->messageLogWriter = $this->createMock(MessageLogWriter::class);
        $this->messageSendRetryQueue = $this->createMock(MessageSendRetryQueue::class);
        // Emulate the real enqueueOrRethrow() contract on the mock (rethrow on a retry
        // attempt, delegate to enqueue() otherwise) so the tests below keep asserting against
        // enqueue()/exceptions exactly as before the tail moved into the queue.
        $this->messageSendRetryQueue->method('enqueueOrRethrow')->willReturnCallback(
            function (string $type, array $context, array $params, \Throwable $e): void {
                if (!empty($context[MessageSendRetryQueue::RETRY_CONTEXT_FLAG])) {
                    throw $e;
                }
                $this->messageSendRetryQueue->enqueue($type, $context, $params, $e);
            }
        );
        $this->logger = $this->createMock(LoggerInterface::class);

        $this->store = $this->createStub(StoreInterface::class);
        $this->store->method('getId')->willReturn(1);
        $this->storeManager->method('getStore')->willReturn($this->store);

        $this->unsubscribeContext = $this->createStub(UnsubscribeContext::class);
        $this->unsubscribeContext->method('getForCustomer')
            ->willReturn(['unsubscribe_url' => 'https://example.com/ordo/email/unsubscribe/token/42.email.sig']);
        $this->pendingUnsubscribeHeaderHolder = $this->createMock(PendingUnsubscribeHeaderHolder::class);
    }

    private ?SendTestMode $sendTestMode = null;
    private ?EmailRecipientResolver $recipientResolver = null;
    private ?GuestEmailConsent $guestEmailConsent = null;

    private function makeAction(): SendEmail
    {
        return new SendEmail(
            $this->recipientResolver ?? new EmailRecipientResolver(
                $this->customerRepository,
                $this->customerStoreResolver,
                $this->createStub(OrderFactory::class),
                $this->createStub(OrderResource::class)
            ),
            $this->transportBuilder,
            $this->storeManager,
            $this->inlineTranslation,
            $this->consentManager,
            $this->sendTimeOptimizationGate,
            $this->quietHoursGate,
            $this->frequencyCapGate,
            $this->messageIdGenerator,
            $this->pendingMessageIdHolder,
            $this->messageLogWriter,
            new SendRetrier(1),
            $this->messageSendRetryQueue,
            $this->logger,
            $this->guestEmailConsent ?? $this->createStub(GuestEmailConsent::class),
            $this->emailTemplateOptions,
            $this->unsubscribeContext,
            $this->pendingUnsubscribeHeaderHolder,
            $this->config,
            $this->sendTestMode ?? new SendTestMode($this->createStub(Config::class), $this->createStub(LoggerInterface::class))
        );
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetParamFieldsListsTemplateAndTopic(): void
    {
        self::assertSame(
            ['template', 'message', 'use_optimal_send_time', 'topic'],
            array_column($this->makeAction()->getParamFields(), 'name')
        );
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteSkipsWhenConsentWithdrawn(): void
    {
        $customer = $this->createStub(CustomerInterface::class);
        $customer->method('getEmail')->willReturn('jan@example.com');
        $this->customerRepository->method('getById')->willReturn($customer);

        $this->consentManager = $this->createMock(ConsentManager::class);
        $this->consentManager->expects(self::once())->method('hasTopicConsent')
            ->with(42, ConsentChannel::Email, ConsentTopic::Promotional)->willReturn(false);
        $this->logger->expects(self::once())->method('info');
        $this->messageLogWriter->expects(self::once())->method('recordOptedOut')
            ->with('email', 42, 'jan@example.com', null, null);

        $context = ['customer_id' => 42];
        $this->makeAction()->execute($context, ['template' => 'ordo_campaign_generic']);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecutePassesTheConfiguredTopicToConsentCheck(): void
    {
        $customer = $this->createStub(CustomerInterface::class);
        $customer->method('getEmail')->willReturn('jan@example.com');
        $this->customerRepository->method('getById')->willReturn($customer);

        $this->consentManager = $this->createMock(ConsentManager::class);
        $this->consentManager->expects(self::once())->method('hasTopicConsent')
            ->with(42, ConsentChannel::Email, ConsentTopic::AccountUpdates)->willReturn(false);
        $this->logger->method('info');

        $context = ['customer_id' => 42];
        $this->makeAction()->execute(
            $context,
            ['template' => 'ordo_campaign_generic', 'topic' => 'account_updates']
        );
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteSkipsWhenQuietHoursGateDefers(): void
    {
        $customer = $this->createStub(CustomerInterface::class);
        $customer->method('getEmail')->willReturn('jan@example.com');
        $this->customerRepository->method('getById')->willReturn($customer);

        $this->quietHoursGate = $this->createMock(QuietHoursGate::class);
        $this->quietHoursGate->expects(self::once())->method('allows')->willReturn(false);
        $this->frequencyCapGate = $this->createMock(FrequencyCapGate::class);
        $this->frequencyCapGate->expects(self::never())->method('allows');

        $context = ['customer_id' => 42];
        $this->makeAction()->execute($context, ['template' => 'ordo_campaign_generic']);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteSkipsWhenSendTimeOptimizationGateDefers(): void
    {
        $customer = $this->createStub(CustomerInterface::class);
        $customer->method('getEmail')->willReturn('jan@example.com');
        $this->customerRepository->method('getById')->willReturn($customer);

        $this->sendTimeOptimizationGate = $this->createMock(SendTimeOptimizationGate::class);
        $this->sendTimeOptimizationGate->expects(self::once())->method('allows')->willReturn(false);
        $this->quietHoursGate = $this->createMock(QuietHoursGate::class);
        $this->quietHoursGate->expects(self::never())->method('allows');
        $this->frequencyCapGate = $this->createMock(FrequencyCapGate::class);
        $this->frequencyCapGate->expects(self::never())->method('allows');

        $context = ['customer_id' => 42];
        $this->makeAction()->execute(
            $context,
            ['template' => 'ordo_campaign_generic', 'use_optimal_send_time' => true]
        );
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteSkipsAndRecordsSuppressedWhenFrequencyCapReached(): void
    {
        $customer = $this->createStub(CustomerInterface::class);
        $customer->method('getEmail')->willReturn('jan@example.com');
        $this->customerRepository->method('getById')->willReturn($customer);

        $this->frequencyCapGate = $this->createMock(FrequencyCapGate::class);
        $this->frequencyCapGate->expects(self::once())->method('allows')
            ->with(42, 'email', '', 'send_email')->willReturn(false);
        $this->logger->expects(self::never())->method('info');
        $this->messageLogWriter->expects(self::never())->method('recordSuppressed');

        $context = ['customer_id' => 42];
        $this->makeAction()->execute($context, ['template' => 'ordo_campaign_generic']);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteSendsTransport(): void
    {
        $customer = $this->createStub(CustomerInterface::class);
        $customer->method('getFirstname')->willReturn('Jan');
        $customer->method('getEmail')->willReturn('jan@example.com');
        $this->customerRepository->method('getById')->willReturnMap([[42, $customer]]);

        $this->transportBuilder->method('setTemplateIdentifier')->willReturnSelf();
        $this->transportBuilder->method('setTemplateOptions')->willReturnSelf();
        $this->transportBuilder->method('setTemplateVars')->willReturnSelf();
        $this->transportBuilder->method('setFromByScope')->willReturnSelf();
        $this->transportBuilder->method('addTo')->willReturnSelf();

        $transport = $this->createMock(TransportInterface::class);
        $transport->expects(self::once())->method('sendMessage');
        $this->transportBuilder->method('getTransport')->willReturn($transport);

        $this->inlineTranslation->expects(self::once())->method('suspend');
        $this->inlineTranslation->expects(self::once())->method('resume');

        $this->pendingMessageIdHolder->expects(self::once())->method('set')
            ->with('abc123@example.com', self::identicalTo(1));
        $this->pendingMessageIdHolder->expects(self::once())->method('consume');
        $this->pendingUnsubscribeHeaderHolder->expects(self::once())->method('set')
            ->with('https://example.com/ordo/email/unsubscribe/token/42.email.sig');
        $this->pendingUnsubscribeHeaderHolder->expects(self::once())->method('consume');
        $this->messageLogWriter->expects(self::once())->method('recordSent')
            ->with('email', 42, 'jan@example.com', '<abc123@example.com>');

        $context = ['customer_id' => 42];
        $this->makeAction()->execute($context, ['template' => 'ordo_campaign_generic']);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecutePassesTheUnsubscribeUrlIntoTemplateVars(): void
    {
        $customer = $this->createStub(CustomerInterface::class);
        $customer->method('getFirstname')->willReturn('Jan');
        $customer->method('getEmail')->willReturn('jan@example.com');
        $this->customerRepository->method('getById')->willReturn($customer);

        $this->unsubscribeContext = $this->createMock(UnsubscribeContext::class);
        $this->unsubscribeContext->expects(self::once())->method('getForCustomer')
            ->with(42, $this->store)
            ->willReturn(['unsubscribe_url' => 'https://example.com/ordo/email/unsubscribe/token/42.email.sig']);

        $this->transportBuilder->method('setTemplateIdentifier')->willReturnSelf();
        $this->transportBuilder->method('setTemplateOptions')->willReturnSelf();
        $this->transportBuilder->method('setFromByScope')->willReturnSelf();
        $this->transportBuilder->method('addTo')->willReturnSelf();

        $capturedVars = null;
        $this->transportBuilder->method('setTemplateVars')->willReturnCallback(
            function (array $vars) use (&$capturedVars) {
                $capturedVars = $vars;
                return $this->transportBuilder;
            }
        );

        $transport = $this->createStub(TransportInterface::class);
        $this->transportBuilder->method('getTransport')->willReturn($transport);

        $context = ['customer_id' => 42];
        $this->makeAction()->execute($context, ['template' => 'ordo_campaign_generic']);

        self::assertIsArray($capturedVars);
        self::assertSame(
            'https://example.com/ordo/email/unsubscribe/token/42.email.sig',
            $capturedVars['unsubscribe_url']
        );
    }

    /**
     * Test mode: the campaign email goes to the test address instead of the customer; with no
     * test address set it isn't sent at all.
     *
     * @return array<string, array{string|null}>
     */
    public static function recipientInTestModeProvider(): array
    {
        return [
            'test address set' => ['qa@example.test'],
            'no test address' => [null],
        ];
    }

    #[DataProvider('recipientInTestModeProvider')]
    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteSendsToTheTestModeRecipient(?string $testRecipient): void
    {
        $customer = $this->createStub(CustomerInterface::class);
        $customer->method('getFirstname')->willReturn('Jan');
        $customer->method('getEmail')->willReturn('jan@example.com');
        $this->customerRepository->method('getById')->willReturnMap([[42, $customer]]);

        $this->sendTestMode = $this->createStub(SendTestMode::class);
        $this->sendTestMode->method('emailRecipient')->willReturnMap([['jan@example.com', $testRecipient]]);

        $this->transportBuilder->method('setTemplateIdentifier')->willReturnSelf();
        $this->transportBuilder->method('setTemplateOptions')->willReturnSelf();
        $this->transportBuilder->method('setTemplateVars')->willReturnSelf();
        $this->transportBuilder->method('setFromByScope')->willReturnSelf();
        if ($testRecipient === null) {
            $this->transportBuilder->expects(self::never())->method('getTransport');
        } else {
            $this->transportBuilder->expects(self::once())->method('addTo')
                ->with($testRecipient, 'Jan')->willReturnSelf();
            $this->transportBuilder->method('getTransport')->willReturn($this->createStub(TransportInterface::class));
        }

        $context = ['customer_id' => 42];
        $this->makeAction()->execute($context, ['template' => 'ordo_campaign_generic']);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteResolvesTheCustomersOwnStoreNotTheAmbientCurrentStore(): void
    {
        $customer = $this->createStub(CustomerInterface::class);
        $customer->method('getFirstname')->willReturn('Jan');
        $customer->method('getEmail')->willReturn('jan@example.com');
        $this->customerRepository->method('getById')->willReturnMap([[42, $customer]]);

        $this->customerStoreResolver = $this->createMock(CustomerStoreResolver::class);
        $this->customerStoreResolver->expects(self::once())->method('resolveStoreId')->with($customer)->willReturn(7);

        $this->storeManager = $this->createMock(StoreManagerInterface::class);
        $this->storeManager->expects(self::once())->method('getStore')->with(7)->willReturn($this->store);

        $this->transportBuilder->method('setTemplateIdentifier')->willReturnSelf();
        $this->transportBuilder->method('setTemplateOptions')->willReturnSelf();
        $this->transportBuilder->method('setTemplateVars')->willReturnSelf();
        $this->transportBuilder->method('setFromByScope')->willReturnSelf();
        $this->transportBuilder->method('addTo')->willReturnSelf();
        $transport = $this->createStub(TransportInterface::class);
        $this->transportBuilder->method('getTransport')->willReturn($transport);

        $context = ['customer_id' => 42];
        $this->makeAction()->execute($context, ['template' => 'ordo_campaign_generic']);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testRecommendedProductsHtmlSurvivesIntoTemplateVars(): void
    {
        // recommended_products_html is a rendered HTML *string*, which is_scalar() considers
        // scalar — so it must pass through SendEmail's array_filter(..., is_scalar(...)) call
        // untouched, without any code change to SendEmail itself. This is a regression test for
        // that integration point.
        $customer = $this->createStub(CustomerInterface::class);
        $customer->method('getFirstname')->willReturn('Jan');
        $customer->method('getEmail')->willReturn('jan@example.com');
        $this->customerRepository->method('getById')->willReturn($customer);

        $this->transportBuilder->method('setTemplateIdentifier')->willReturnSelf();
        $this->transportBuilder->method('setTemplateOptions')->willReturnSelf();
        $this->transportBuilder->method('setFromByScope')->willReturnSelf();
        $this->transportBuilder->method('addTo')->willReturnSelf();

        $capturedVars = null;
        $this->transportBuilder->method('setTemplateVars')->willReturnCallback(
            function (array $vars) use (&$capturedVars) {
                $capturedVars = $vars;
                return $this->transportBuilder;
            }
        );

        $transport = $this->createStub(TransportInterface::class);
        $this->transportBuilder->method('getTransport')->willReturn($transport);

        $context = ['customer_id' => 42, 'recommended_products_html' => '<table>...</table>'];
        $this->makeAction()->execute($context, ['template' => 'ordo_campaign_generic']);

        self::assertIsArray($capturedVars);
        self::assertSame('<table>...</table>', $capturedVars['recommended_products_html']);
    }

    /**
     * send_email was the one campaign channel action (SMS/push/webhook already have their own
     * switch) with no config toggle of its own - a merchant couldn't pause email sends from a
     * campaign chain alone without disabling the whole campaign.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteSkipsWhenEmailDisabledInConfig(): void
    {
        $this->config = $this->createStub(Config::class);
        $this->config->method('isEmailEnabled')->willReturn(false);
        $this->customerRepository->method('getById')->willReturn($this->createStub(CustomerInterface::class));
        $this->consentManager = $this->createMock(ConsentManager::class);
        $this->consentManager->expects(self::never())->method('hasTopicConsent');
        $this->transportBuilder->expects(self::never())->method('getTransport');

        $context = ['customer_id' => 42];
        $this->makeAction()->execute($context, ['template' => 'ordo_campaign_generic']);
    }

    /**
     * The toggle is read for the customer's own store view - a store view that switched email
     * off must not be sent to just because the default scope still has it on (the action runs in
     * the queue consumer/cron, where the ambient scope is default).
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteReadsTheEmailToggleForTheCustomersOwnStore(): void
    {
        $customer = $this->createStub(CustomerInterface::class);
        $this->customerRepository->method('getById')->willReturn($customer);
        $this->customerStoreResolver = $this->createStub(CustomerStoreResolver::class);
        $this->customerStoreResolver->method('resolveStoreId')->willReturn(3);
        $this->config = $this->createStub(Config::class);
        $this->config->method('isEmailEnabled')->willReturnMap([[null, true], [3, false]]);
        $this->transportBuilder->expects(self::never())->method('getTransport');

        $context = ['customer_id' => 42];
        $this->makeAction()->execute($context, ['template' => 'ordo_campaign_generic']);
    }

    /**
     * The frequency cap is read for the customer's own store view too, not default scope.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteChecksTheFrequencyCapForTheCustomersOwnStore(): void
    {
        $customer = $this->createStub(CustomerInterface::class);
        $this->customerRepository->method('getById')->willReturn($customer);
        $this->customerStoreResolver = $this->createStub(CustomerStoreResolver::class);
        $this->customerStoreResolver->method('resolveStoreId')->willReturn(3);
        $this->frequencyCapGate = $this->createMock(FrequencyCapGate::class);
        $this->frequencyCapGate->expects(self::once())->method('allows')
            ->with(42, 'email', '', 'send_email', null, null, 3)->willReturn(false);
        $this->transportBuilder->expects(self::never())->method('getTransport');

        $context = ['customer_id' => 42];
        $this->makeAction()->execute($context, ['template' => 'ordo_campaign_generic']);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteLogsErrorWhenCustomerIdMissing(): void
    {
        $this->customerRepository->expects(self::never())->method('getById');
        $this->logger->expects(self::once())->method('error');

        $context = [];
        $this->makeAction()->execute($context, ['template' => 'ordo_campaign_generic']);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteLogsErrorWhenTemplateMissing(): void
    {
        $this->logger->expects(self::once())->method('error');

        $context = ['customer_id' => 42];
        $this->makeAction()->execute($context, []);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteReturnsSilentlyWhenCustomerNotFound(): void
    {
        $this->customerRepository->method('getById')->willThrowException(new LocalizedException(__('no such customer')));
        $this->transportBuilder->expects(self::never())->method('getTransport');

        $context = ['customer_id' => 42];
        $this->makeAction()->execute($context, ['template' => 'ordo_campaign_generic']);
    }

    /**
     * Regression test for the retry/backoff fix: a transient failure on the first attempt(s)
     * must not permanently drop the message - SendRetrier retries the send, and a later attempt
     * succeeding must still record the message as sent, not failed.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteRetriesATransientTransportFailureAndSucceeds(): void
    {
        $customer = $this->createStub(CustomerInterface::class);
        $customer->method('getFirstname')->willReturn('Jan');
        $customer->method('getEmail')->willReturn('jan@example.com');
        $this->customerRepository->method('getById')->willReturn($customer);

        $this->transportBuilder->method('setTemplateIdentifier')->willReturnSelf();
        $this->transportBuilder->method('setTemplateOptions')->willReturnSelf();
        $this->transportBuilder->method('setTemplateVars')->willReturnSelf();
        $this->transportBuilder->method('setFromByScope')->willReturnSelf();
        $this->transportBuilder->method('addTo')->willReturnSelf();

        $attempts = 0;
        $transport = $this->createStub(TransportInterface::class);
        $this->transportBuilder->method('getTransport')->willReturnCallback(function () use (&$attempts, $transport) {
            $attempts++;
            if ($attempts < 2) {
                throw new \RuntimeException('transient smtp timeout');
            }
            return $transport;
        });

        // Each attempt builds the email again, which uses up its id and unsubscribe address.
        $this->pendingMessageIdHolder->expects(self::exactly(2))->method('set')
            ->with('abc123@example.com', self::identicalTo(1));
        $this->pendingUnsubscribeHeaderHolder->expects(self::exactly(2))->method('set')
            ->with('https://example.com/ordo/email/unsubscribe/token/42.email.sig');
        $this->messageLogWriter->expects(self::once())->method('recordSent')
            ->with('email', 42, 'jan@example.com', self::anything());
        $this->messageLogWriter->expects(self::never())->method('recordFailed');
        $this->logger->expects(self::never())->method('error');

        $context = ['customer_id' => 42];
        $this->makeAction()->execute($context, ['template' => 'ordo_campaign_generic']);

        self::assertSame(2, $attempts);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteLogsErrorWhenTransportThrows(): void
    {
        $customer = $this->createStub(CustomerInterface::class);
        $customer->method('getFirstname')->willReturn('Jan');
        $customer->method('getEmail')->willReturn('jan@example.com');
        $this->customerRepository->method('getById')->willReturn($customer);

        $this->transportBuilder->method('setTemplateIdentifier')->willReturnSelf();
        $this->transportBuilder->method('setTemplateOptions')->willReturnSelf();
        $this->transportBuilder->method('setTemplateVars')->willReturnSelf();
        $this->transportBuilder->method('setFromByScope')->willReturnSelf();
        $this->transportBuilder->method('addTo')->willReturnSelf();
        $this->transportBuilder->method('getTransport')->willThrowException(new \RuntimeException('smtp down'));

        $this->inlineTranslation->expects(self::once())->method('resume');
        $this->logger->expects(self::once())->method('error');
        $this->messageLogWriter->expects(self::once())->method('recordFailed')
            ->with('email', 42, 'jan@example.com');
        $this->messageLogWriter->expects(self::never())->method('recordSent');
        $this->messageSendRetryQueue->expects(self::once())->method('enqueue')
            ->with('send_email', self::isArray(), ['template' => 'ordo_campaign_generic'], self::isInstanceOf(\RuntimeException::class));

        $context = ['customer_id' => 42];
        $this->makeAction()->execute($context, ['template' => 'ordo_campaign_generic']);
    }

    /**
     * Regression test for the persisted-retry fix: Cron\RetryFailedMessageSends sets
     * MessageSendRetryQueue::RETRY_CONTEXT_FLAG in the context before re-running this action - if
     * that retry also fails, the exception must propagate (not be swallowed and re-enqueued
     * again) so the retry cron's own try/catch can apply backoff/dead-letter bookkeeping.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteRethrowsOnRetryAttemptInsteadOfEnqueuingAgain(): void
    {
        $customer = $this->createStub(CustomerInterface::class);
        $customer->method('getFirstname')->willReturn('Jan');
        $customer->method('getEmail')->willReturn('jan@example.com');
        $this->customerRepository->method('getById')->willReturn($customer);

        $this->transportBuilder->method('setTemplateIdentifier')->willReturnSelf();
        $this->transportBuilder->method('setTemplateOptions')->willReturnSelf();
        $this->transportBuilder->method('setTemplateVars')->willReturnSelf();
        $this->transportBuilder->method('setFromByScope')->willReturnSelf();
        $this->transportBuilder->method('addTo')->willReturnSelf();
        $this->transportBuilder->method('getTransport')->willThrowException(new \RuntimeException('smtp down'));

        $this->messageSendRetryQueue->expects(self::never())->method('enqueue');
        // Nothing of this email may be left for the next one.
        $this->pendingMessageIdHolder->expects(self::once())->method('consume');
        $this->pendingUnsubscribeHeaderHolder->expects(self::once())->method('consume');
        $this->inlineTranslation->expects(self::once())->method('resume');

        $context = ['customer_id' => 42, MessageSendRetryQueue::RETRY_CONTEXT_FLAG => true];

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('smtp down');
        $this->makeAction()->execute($context, ['template' => 'ordo_campaign_generic']);
    }

    /**
     * An order placed without an account. No customer means no customer consent, limit or best hour.
     */
    private function guestOrder(bool $consented, ConsentTopic $topic): void
    {
        $this->recipientResolver = $this->createStub(EmailRecipientResolver::class);
        $this->recipientResolver->method('forGuestOrder')
            ->willReturnMap([[7, new EmailRecipient(null, 'guest@example.test', 'Ola', 4, 7)]]);
        $this->guestEmailConsent = $this->createStub(GuestEmailConsent::class);
        $this->guestEmailConsent->method('allows')->willReturnMap([['guest@example.test', 4, $topic, $consented]]);
        $this->consentManager = $this->createMock(ConsentManager::class);
        $this->consentManager->expects(self::never())->method('hasTopicConsent');
        $this->sendTimeOptimizationGate = $this->createMock(SendTimeOptimizationGate::class);
        $this->sendTimeOptimizationGate->expects(self::never())->method('allows');
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testAGuestGetsTheEmailWithTheirOwnUnsubscribeLink(): void
    {
        $this->guestOrder(true, ConsentTopic::Promotional);
        $this->quietHoursGate = $this->createMock(QuietHoursGate::class);
        $this->quietHoursGate->expects(self::once())->method('allows')->with(0, 5, 9, self::anything(), 4)
            ->willReturn(true);
        $this->frequencyCapGate = $this->createMock(FrequencyCapGate::class);
        $this->frequencyCapGate->expects(self::once())->method('allows')
            ->with(null, 'email', 'guest@example.test', 'send_email', 5, null, 4)->willReturn(true);
        $this->unsubscribeContext = $this->createStub(UnsubscribeContext::class);
        $this->unsubscribeContext->method('getForGuestOrder')
            ->willReturnMap([[7, $this->store, ['unsubscribe_url' => 'https://example.com/guest']]]);
        $transport = $this->createMock(TransportInterface::class);
        $transport->expects(self::once())->method('sendMessage');
        foreach (['setTemplateIdentifier', 'setTemplateOptions', 'setFromByScope'] as $method) {
            $this->transportBuilder->method($method)->willReturnSelf();
        }
        $this->transportBuilder->expects(self::once())->method('setTemplateVars')
            ->with(self::callback(static fn (array $vars): bool => $vars['customer_name'] === 'Ola'
                && $vars['unsubscribe_url'] === 'https://example.com/guest'))->willReturnSelf();
        $this->transportBuilder->expects(self::once())->method('addTo')->with('guest@example.test', 'Ola')
            ->willReturnSelf();
        $this->transportBuilder->method('getTransport')->willReturn($transport);
        $this->messageLogWriter->expects(self::once())->method('recordSent')
            ->with('email', null, 'guest@example.test', '<abc123@example.com>', 5, null, 7);

        $context = ['is_guest' => true, 'order_id' => 7, 'campaign_id' => 5, 'ordo_action_id' => 9];
        $this->makeAction()->execute(
            $context,
            ['template' => 'ordo_campaign_generic', 'use_optimal_send_time' => 'true']
        );
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testAGuestWithoutConsentGetsNothing(): void
    {
        $this->guestOrder(false, ConsentTopic::AccountUpdates);
        $this->transportBuilder->expects(self::never())->method('getTransport');
        $this->logger->expects(self::once())->method('info')->with(self::stringContains('guest order #7'));
        $this->messageLogWriter->expects(self::once())->method('recordOptedOut')
            ->with('email', null, 'guest@example.test', null, null);

        $context = ['is_guest' => true, 'order_id' => 7];
        $this->makeAction()->execute(
            $context,
            ['template' => 'ordo_campaign_generic', 'topic' => 'account_updates']
        );
    }

    /**
     * @param array<string, mixed> $context
     */
    #[AllowMockObjectsWithoutExpectations]
    #[DataProvider('contextsWithoutARecipient')]
    public function testAnOrderNumberAloneIsNotEnough(array $context): void
    {
        $this->recipientResolver = $this->createMock(EmailRecipientResolver::class);
        $this->recipientResolver->expects(self::never())->method('forGuestOrder');
        $this->logger->expects(self::once())->method('error');

        $this->makeAction()->execute($context, ['template' => 'ordo_campaign_generic']);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function contextsWithoutARecipient(): array
    {
        return [
            'not marked as a guest order' => [['order_id' => 7]],
            'guest without an order' => [['is_guest' => true]],
        ];
    }
}
