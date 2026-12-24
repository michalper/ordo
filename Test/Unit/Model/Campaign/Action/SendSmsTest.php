<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\Campaign\Action;

use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Framework\Api\AttributeInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\App\Emulation;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\Campaign\Action\SendRetrier;
use Ordo\Automation\Model\Campaign\Action\SendSms;
use Ordo\Automation\Model\Campaign\FrequencyCapGate;
use Ordo\Automation\Model\Campaign\MessageSendRetryQueue;
use Ordo\Automation\Model\Campaign\QuietHoursGate;
use Ordo\Automation\Model\ConsentChannel;
use Ordo\Automation\Model\ConsentManager;
use Ordo\Automation\Model\ConsentTopic;
use Ordo\Automation\Model\CustomerStoreResolver;
use Ordo\Automation\Model\Sms\MessageLogWriter;
use Ordo\Automation\Model\Sms\OptedOutException;
use Ordo\Automation\Model\Sms\PhoneNumberResolver;
use Ordo\Automation\Model\Sms\SmsSenderInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class SendSmsTest extends TestCase
{
    private CustomerRepositoryInterface $customerRepository;
    private SmsSenderInterface $smsSender;
    private Config $config;
    private MessageLogWriter $messageLogWriter;
    private ConsentManager $consentManager;
    private QuietHoursGate $quietHoursGate;
    private FrequencyCapGate $frequencyCapGate;
    private MessageSendRetryQueue&\PHPUnit\Framework\MockObject\MockObject $messageSendRetryQueue;
    private LoggerInterface $logger;
    private CustomerStoreResolver $customerStoreResolver;

    private Emulation $emulation;

    protected function setUp(): void
    {
        $this->emulation = $this->createStub(Emulation::class);
        $this->customerRepository = $this->createMock(CustomerRepositoryInterface::class);
        $this->smsSender = $this->createMock(SmsSenderInterface::class);
        $this->config = $this->createMock(Config::class);
        $this->messageLogWriter = $this->createMock(MessageLogWriter::class);
        $this->customerStoreResolver = $this->createStub(CustomerStoreResolver::class);
        $this->customerStoreResolver->method('resolveStoreId')->willReturn(null);
        $this->consentManager = $this->createStub(ConsentManager::class);
        $this->consentManager->method('hasTopicConsent')->willReturn(true);
        $this->quietHoursGate = $this->createStub(QuietHoursGate::class);
        $this->quietHoursGate->method('allows')->willReturn(true);
        $this->frequencyCapGate = $this->createStub(FrequencyCapGate::class);
        $this->frequencyCapGate->method('allows')->willReturn(true);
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

        $this->config->method('isSmsEnabled')->willReturn(true);
    }

    private function makeAction(): SendSms
    {
        return new SendSms(
            $this->customerRepository,
            $this->smsSender,
            $this->config,
            $this->messageLogWriter,
            $this->consentManager,
            $this->quietHoursGate,
            $this->frequencyCapGate,
            new SendRetrier(1),
            $this->messageSendRetryQueue,
            $this->logger,
            $this->customerStoreResolver,
            new PhoneNumberResolver(),
            $this->emulation
        );
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteSkipsAndRecordsOptedOutWhenConsentWithdrawn(): void
    {
        $this->customerRepository->method('getById')->willReturn($this->customerWithPhone('+15551234567'));
        $this->consentManager = $this->createMock(ConsentManager::class);
        $this->consentManager->expects(self::once())->method('hasTopicConsent')
            ->with(42, ConsentChannel::Sms, ConsentTopic::Promotional)->willReturn(false);
        $this->smsSender->expects(self::never())->method('send');
        $this->logger->expects(self::once())->method('info');
        $this->messageLogWriter->expects(self::once())->method('recordOptedOut')
            ->with('sms', 42, '+15551234567');

        $context = ['customer_id' => 42];
        $this->makeAction()->execute($context, ['message' => 'hello']);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteSkipsWhenQuietHoursGateDefers(): void
    {
        $this->customerRepository->method('getById')->willReturn($this->customerWithPhone('+15551234567'));
        $this->quietHoursGate = $this->createMock(QuietHoursGate::class);
        $this->quietHoursGate->expects(self::once())->method('allows')->willReturn(false);
        $this->frequencyCapGate = $this->createMock(FrequencyCapGate::class);
        $this->frequencyCapGate->expects(self::never())->method('allows');
        $this->smsSender->expects(self::never())->method('send');

        $context = ['customer_id' => 42];
        $this->makeAction()->execute($context, ['message' => 'hello']);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteSkipsAndRecordsSuppressedWhenFrequencyCapReached(): void
    {
        $this->customerRepository->method('getById')->willReturn($this->customerWithPhone('+15551234567'));
        $this->frequencyCapGate = $this->createMock(FrequencyCapGate::class);
        $this->frequencyCapGate->expects(self::once())->method('allows')
            ->with(42, 'sms', '+15551234567', 'send_sms')->willReturn(false);
        $this->smsSender->expects(self::never())->method('send');
        $this->logger->expects(self::never())->method('info');
        $this->messageLogWriter->expects(self::never())->method('recordSuppressed');

        $context = ['customer_id' => 42];
        $this->makeAction()->execute($context, ['message' => 'hello']);
    }

    /**
     * The sender reads its settings (sender number, API keys) for the current store, which in the
     * queue consumer/cron is the default one - the send has to run in the customer's own store.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteSendsInsideTheCustomersOwnStore(): void
    {
        $this->customerRepository->method('getById')->willReturn($this->customerWithPhone('+15551234567'));
        $this->customerStoreResolver = $this->createStub(CustomerStoreResolver::class);
        $this->customerStoreResolver->method('resolveStoreId')->willReturn(2);
        $calls = [];
        $this->emulation = $this->createMock(Emulation::class);
        $this->emulation->expects(self::once())->method('startEnvironmentEmulation')
            ->with(2, 'frontend', true)
            ->willReturnCallback(function () use (&$calls): void {
                $calls[] = 'start';
            });
        $this->emulation->expects(self::once())->method('stopEnvironmentEmulation')
            ->willReturnCallback(function () use (&$calls) {
                $calls[] = 'stop';
                return $this->emulation;
            });
        $this->smsSender->expects(self::once())->method('send')
            ->willReturnCallback(function () use (&$calls): string {
                $calls[] = 'send';
                return 'SM123';
            });

        $context = ['customer_id' => 42];
        $this->makeAction()->execute($context, ['message' => 'hello']);

        self::assertSame(['start', 'send', 'stop'], $calls);
    }

    /**
     * The store emulation is closed even when the send itself throws.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteStopsTheStoreEmulationWhenTheSendThrows(): void
    {
        $this->customerRepository->method('getById')->willReturn($this->customerWithPhone('+15551234567'));
        $this->customerStoreResolver = $this->createStub(CustomerStoreResolver::class);
        $this->customerStoreResolver->method('resolveStoreId')->willReturn(2);
        $this->emulation = $this->createMock(Emulation::class);
        $this->emulation->expects(self::once())->method('startEnvironmentEmulation');
        $this->emulation->expects(self::once())->method('stopEnvironmentEmulation');
        $this->smsSender->method('send')->willThrowException(new \RuntimeException('Twilio down'));

        $context = ['customer_id' => 42];
        $this->makeAction()->execute($context, ['message' => 'hello']);
    }

    /**
     * A customer whose store can't be resolved is sent as before, without any store emulation.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteSendsWithoutStoreEmulationWhenTheCustomersStoreIsUnknown(): void
    {
        $this->customerRepository->method('getById')->willReturn($this->customerWithPhone('+15551234567'));
        $this->emulation = $this->createMock(Emulation::class);
        $this->emulation->expects(self::never())->method('startEnvironmentEmulation');
        $this->smsSender->expects(self::once())->method('send')->willReturn('SM123');

        $context = ['customer_id' => 42];
        $this->makeAction()->execute($context, ['message' => 'hello']);
    }

    /**
     * The frequency cap is read for the customer's own store view too, not default scope.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteChecksTheFrequencyCapForTheCustomersOwnStore(): void
    {
        $this->customerRepository->method('getById')->willReturn($this->customerWithPhone('+15551234567'));
        $this->customerStoreResolver = $this->createStub(CustomerStoreResolver::class);
        $this->customerStoreResolver->method('resolveStoreId')->willReturn(5);
        $this->frequencyCapGate = $this->createMock(FrequencyCapGate::class);
        $this->frequencyCapGate->expects(self::once())->method('allows')
            ->with(42, 'sms', '+15551234567', 'send_sms', null, null, 5)->willReturn(false);
        $this->smsSender->expects(self::never())->method('send');

        $context = ['customer_id' => 42];
        $this->makeAction()->execute($context, ['message' => 'hello']);
    }

    private function customerWithPhone(?string $phone): CustomerInterface
    {
        $customer = $this->createStub(CustomerInterface::class);
        if ($phone === null) {
            $customer->method('getCustomAttribute')->willReturn(null);
        } else {
            $attribute = $this->createStub(AttributeInterface::class);
            $attribute->method('getValue')->willReturn($phone);
            $customer->method('getCustomAttribute')->willReturn($attribute);
        }

        return $customer;
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteSendsSms(): void
    {
        $this->customerRepository->method('getById')->willReturnMap([[42, $this->customerWithPhone('+15551234567')]]);
        $this->smsSender->expects(self::once())->method('send')->with('+15551234567', 'hello')->willReturn('SM123');
        $this->messageLogWriter->expects(self::once())->method('recordSent')
            ->with('sms', 42, '+15551234567', 'SM123');
        $this->logger->expects(self::never())->method('error');

        $context = ['customer_id' => 42];
        $this->makeAction()->execute($context, ['message' => 'hello']);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteSubstitutesRecommendedProductsTextTokenIntoMessage(): void
    {
        $this->customerRepository->method('getById')->willReturnMap([[42, $this->customerWithPhone('+15551234567')]]);
        $this->smsSender->expects(self::once())->method('send')
            ->with('+15551234567', 'Hi! Recommended for you: Widget - $19.99')
            ->willReturn('SM123');

        $context = ['customer_id' => 42, 'recommended_products_text' => 'Recommended for you: Widget - $19.99'];
        $this->makeAction()->execute($context, ['message' => 'Hi! {{recommended_products_text}}']);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteSubstitutesTheTokenWithAnEmptyStringWhenNoRecommendationRanBeforeIt(): void
    {
        $this->customerRepository->method('getById')->willReturnMap([[42, $this->customerWithPhone('+15551234567')]]);
        $this->smsSender->expects(self::once())->method('send')
            ->with('+15551234567', 'Hi! ')
            ->willReturn('SM123');

        $context = ['customer_id' => 42];
        $this->makeAction()->execute($context, ['message' => 'Hi! {{recommended_products_text}}']);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteLogsErrorWhenCustomerIdMissing(): void
    {
        $this->customerRepository->expects(self::never())->method('getById');
        $this->smsSender->expects(self::never())->method('send');
        $this->logger->expects(self::once())->method('error');

        $context = [];
        $this->makeAction()->execute($context, ['message' => 'hello']);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testAGuestOrderIsNotAnError(): void
    {
        $this->logger->expects(self::never())->method('error');
        $this->smsSender->expects(self::never())->method(self::anything());

        $context = ['is_guest' => true, 'order_id' => 5];
        $this->makeAction()->execute($context, ['message' => 'Hello']);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteLogsErrorWhenCustomerIdIsZero(): void
    {
        $this->customerRepository->expects(self::never())->method('getById');
        $this->smsSender->expects(self::never())->method('send');
        $this->logger->expects(self::once())->method('error');

        $context = ['customer_id' => 0];
        $this->makeAction()->execute($context, ['message' => 'hello']);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteLogsErrorWhenCustomerIdIsNegative(): void
    {
        $this->customerRepository->expects(self::never())->method('getById');
        $this->smsSender->expects(self::never())->method('send');
        $this->logger->expects(self::once())->method('error');

        $context = ['customer_id' => -5];
        $this->makeAction()->execute($context, ['message' => 'hello']);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteSkipsQuietlyWhenSmsDisabled(): void
    {
        $this->config = $this->createMock(Config::class);
        $this->config->method('isSmsEnabled')->willReturn(false);
        $this->customerRepository->method('getById')->willReturn($this->customerWithPhone('+15551234567'));

        $this->smsSender->expects(self::never())->method('send');
        $this->logger->expects(self::never())->method('error');
        $this->logger->expects(self::once())->method('debug');

        $context = ['customer_id' => 42];
        $this->makeAction()->execute($context, ['message' => 'hello']);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteChecksSmsEnabledForTheCustomersOwnStore(): void
    {
        $customer = $this->customerWithPhone('+15551234567');
        $this->customerRepository->method('getById')->willReturn($customer);

        $this->customerStoreResolver = $this->createMock(CustomerStoreResolver::class);
        $this->customerStoreResolver->expects(self::once())->method('resolveStoreId')->with($customer)->willReturn(7);

        $this->config = $this->createMock(Config::class);
        $this->config->expects(self::once())->method('isSmsEnabled')->with(7)->willReturn(false);

        $context = ['customer_id' => 42];
        $this->makeAction()->execute($context, ['message' => 'hello']);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteReturnsSilentlyWhenCustomerNotFound(): void
    {
        $this->customerRepository->method('getById')->willThrowException(new LocalizedException(__('no such customer')));
        $this->smsSender->expects(self::never())->method('send');

        $context = ['customer_id' => 42];
        $this->makeAction()->execute($context, ['message' => 'hello']);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteLogsErrorWhenPhoneAttributeMissing(): void
    {
        $this->customerRepository->method('getById')->willReturn($this->customerWithPhone(null));
        $this->smsSender->expects(self::never())->method('send');
        $this->logger->expects(self::once())->method('error');

        $context = ['customer_id' => 42];
        $this->makeAction()->execute($context, ['message' => 'hello']);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteLogsErrorWhenPhoneAttributeEmpty(): void
    {
        $this->customerRepository->method('getById')->willReturn($this->customerWithPhone('   '));
        $this->smsSender->expects(self::never())->method('send');
        $this->logger->expects(self::once())->method('error');

        $context = ['customer_id' => 42];
        $this->makeAction()->execute($context, ['message' => 'hello']);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteLogsErrorAndRecordsFailedWhenPhoneIsNotValidE164(): void
    {
        $this->customerRepository->method('getById')->willReturn($this->customerWithPhone('0123456789'));
        $this->smsSender->expects(self::never())->method('send');
        $this->logger->expects(self::once())->method('error');
        $this->messageLogWriter->expects(self::once())->method('recordFailed')
            ->with('sms', 42, '0123456789');

        $context = ['customer_id' => 42];
        $this->makeAction()->execute($context, ['message' => 'hello']);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteLogsErrorWhenMessageMissing(): void
    {
        $this->customerRepository->method('getById')->willReturn($this->customerWithPhone('+15551234567'));
        $this->smsSender->expects(self::never())->method('send');
        $this->logger->expects(self::once())->method('error');

        $context = ['customer_id' => 42];
        $this->makeAction()->execute($context, []);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteLogsErrorWhenMessageEmpty(): void
    {
        $this->customerRepository->method('getById')->willReturn($this->customerWithPhone('+15551234567'));
        $this->smsSender->expects(self::never())->method('send');
        $this->logger->expects(self::once())->method('error');

        $context = ['customer_id' => 42];
        $this->makeAction()->execute($context, ['message' => '   ']);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteLogsErrorWhenSenderThrowsAndDoesNotRethrow(): void
    {
        $this->customerRepository->method('getById')->willReturn($this->customerWithPhone('+15551234567'));
        $this->smsSender->expects(self::exactly(3))->method('send')
            ->willThrowException(new \RuntimeException('twilio down'));
        $this->logger->expects(self::once())->method('error');
        $this->messageLogWriter->expects(self::once())->method('recordFailed')->with('sms', 42, '+15551234567');
        $this->messageSendRetryQueue->expects(self::once())->method('enqueue')
            ->with('send_sms', self::isArray(), ['message' => 'hello'], self::isInstanceOf(\RuntimeException::class));

        $context = ['customer_id' => 42];
        $this->makeAction()->execute($context, ['message' => 'hello']);

        self::assertTrue(true, 'execute() must not rethrow');
    }

    /**
     * Regression test for the persisted-retry fix: on a retry attempt (MessageSendRetryQueue::
     * RETRY_CONTEXT_FLAG set), a failure must propagate instead of being swallowed and
     * re-enqueued again, so Cron\RetryFailedMessageSends can apply backoff/dead-letter
     * bookkeeping.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteRethrowsOnRetryAttemptInsteadOfEnqueuingAgain(): void
    {
        $this->customerRepository->method('getById')->willReturn($this->customerWithPhone('+15551234567'));
        $this->smsSender->method('send')->willThrowException(new \RuntimeException('twilio down'));
        $this->messageSendRetryQueue->expects(self::never())->method('enqueue');

        $context = ['customer_id' => 42, MessageSendRetryQueue::RETRY_CONTEXT_FLAG => true];

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('twilio down');
        $this->makeAction()->execute($context, ['message' => 'hello']);
    }

    /**
     * Regression test for the retry/backoff fix: a transient failure on the first attempt(s)
     * must not permanently drop the message - a later attempt succeeding must still record the
     * message as sent, not failed.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteRetriesATransientSendFailureAndSucceeds(): void
    {
        $this->customerRepository->method('getById')->willReturn($this->customerWithPhone('+15551234567'));
        $this->smsSender->expects(self::exactly(2))->method('send')->willReturnCallback(
            function () {
                static $calls = 0;
                $calls++;
                if ($calls < 2) {
                    throw new \RuntimeException('transient timeout');
                }
                return 'SM123';
            }
        );
        $this->messageLogWriter->expects(self::once())->method('recordSent')->with('sms', 42, '+15551234567', 'SM123');
        $this->messageLogWriter->expects(self::never())->method('recordFailed');
        $this->logger->expects(self::never())->method('error');

        $context = ['customer_id' => 42];
        $this->makeAction()->execute($context, ['message' => 'hello']);
    }

    /**
     * Regression test: OptedOutException means "this number opted out via STOP" - permanently
     * invalid, so it must fail fast on the first attempt, not burn through every retry.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteLogsInfoAndRecordsOptedOutWhenSenderThrowsOptedOutException(): void
    {
        $this->customerRepository->method('getById')->willReturn($this->customerWithPhone('+15551234567'));
        $this->smsSender->expects(self::once())->method('send')
            ->willThrowException(new OptedOutException('+15551234567 has opted out of SMS.'));
        $this->logger->expects(self::never())->method('error');
        $this->logger->expects(self::once())->method('info');
        $this->messageLogWriter->expects(self::once())->method('recordOptedOut')->with('sms', 42, '+15551234567');
        $this->messageLogWriter->expects(self::never())->method('recordFailed');

        $context = ['customer_id' => 42];
        $this->makeAction()->execute($context, ['message' => 'hello']);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetParamFieldsListsMessageAndTopic(): void
    {
        self::assertSame(
            ['message', 'topic'],
            array_column($this->makeAction()->getParamFields(), 'name')
        );
    }
}
