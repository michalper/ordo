<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\Campaign\Action;

use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\Campaign\Action\OrderContextResolver;
use Ordo\Automation\Model\CustomerStoreResolver;
use Ordo\Automation\Model\WebsiteDefaultStores;
use Ordo\Automation\Model\Campaign\Action\OutboundConversionApiSender;
use Ordo\Automation\Model\Campaign\Action\SendRetrier;
use Ordo\Automation\Model\Campaign\Action\SendWebhook;
use Ordo\Automation\Model\Campaign\MessageSendRetryQueue;
use Ordo\Automation\Model\Http\JsonApiClient;
use Ordo\Automation\Model\Push\PushEndpointValidator;
use Ordo\Automation\Model\RateLimit\OutboundRateLimiter;
use Ordo\Automation\Model\Webhook\WebhookSignatureValidator;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

class SendWebhookTest extends TestCase
{
    private Config $config;
    private JsonApiClient $jsonApiClient;
    private WebhookSignatureValidator $signatureValidator;
    private OutboundRateLimiter $rateLimiter;
    private MessageSendRetryQueue $messageSendRetryQueue;
    private LoggerInterface $logger;
    private OutboundConversionApiSender $sender;
    private PushEndpointValidator $endpointValidator;
    private OrderRepositoryInterface $orderRepository;
    private CustomerRepositoryInterface $customerRepository;

    protected function setUp(): void
    {
        $this->orderRepository = $this->createStub(OrderRepositoryInterface::class);
        $this->customerRepository = $this->createStub(CustomerRepositoryInterface::class);
        $this->config = $this->createMock(Config::class);
        $this->config->method('isWebhookEnabled')->willReturn(true);
        $this->config->method('getWebhookOutboundUrl')->willReturn('https://erp.example.com/inbound');
        $this->config->method('getWebhookOutboundSecret')->willReturn('a-real-secret');
        $this->config->method('getWebhookMaxRequestsPerSecond')->willReturn(0);
        $this->jsonApiClient = $this->createMock(JsonApiClient::class);
        $this->endpointValidator = $this->createMock(PushEndpointValidator::class);
        $this->endpointValidator->method('resolvePinnedIp')->willReturn('93.184.216.34');
        $this->signatureValidator = new WebhookSignatureValidator();
        $this->rateLimiter = $this->createStub(OutboundRateLimiter::class);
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
        $this->sender = new OutboundConversionApiSender(
            $this->jsonApiClient,
            $this->rateLimiter,
            new SendRetrier(1),
            $this->messageSendRetryQueue,
            $this->logger
        );
    }

    private function makeAction(): SendWebhook
    {
        return new SendWebhook(
            $this->config,
            $this->signatureValidator,
            $this->sender,
            $this->endpointValidator,
            $this->logger,
            new OrderContextResolver($this->orderRepository),
            $this->customerRepository,
            new CustomerStoreResolver($this->createStub(WebsiteDefaultStores::class))
        );
    }

    private function configDisabledFor(int $storeId): Config
    {
        $config = $this->createMock(Config::class);
        $config->expects(self::once())->method('isWebhookEnabled')->with($storeId)->willReturn(false);

        return $config;
    }

    /**
     * Settings are read for the order's store view when the context has an order - the action
     * runs in the queue consumer/cron, where the ambient scope is the default store.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testReadsTheSettingsOfTheOrdersStoreView(): void
    {
        $order = $this->createStub(OrderInterface::class);
        $order->method('getStoreId')->willReturn(3);
        $this->orderRepository = $this->createStub(OrderRepositoryInterface::class);
        $this->orderRepository->method('get')->willReturn($order);
        $this->config = $this->configDisabledFor(3);
        $this->jsonApiClient->expects(self::never())->method('postJson');

        $context = ['order_id' => 55, 'customer_id' => 7];
        $this->makeAction()->execute($context, []);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testReadsTheSettingsOfTheCustomersStoreViewWhenThereIsNoOrder(): void
    {
        $customer = $this->createStub(CustomerInterface::class);
        $customer->method('getStoreId')->willReturn(4);
        $this->customerRepository = $this->createStub(CustomerRepositoryInterface::class);
        $this->customerRepository->method('getById')->willReturn($customer);
        $this->config = $this->configDisabledFor(4);
        $this->jsonApiClient->expects(self::never())->method('postJson');

        $context = ['customer_id' => 7];
        $this->makeAction()->execute($context, []);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testFallsBackToTheMainSettingWhenTheCustomerCannotBeLoaded(): void
    {
        $this->customerRepository = $this->createStub(CustomerRepositoryInterface::class);
        $this->customerRepository->method('getById')->willThrowException(new NoSuchEntityException());
        $this->config = $this->createMock(Config::class);
        $this->config->expects(self::once())->method('isWebhookEnabled')->with(null)->willReturn(false);

        $context = ['customer_id' => 7];
        $this->makeAction()->execute($context, []);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testSendsSignedPayloadToConfiguredUrl(): void
    {
        $this->jsonApiClient->expects(self::once())
            ->method('postJson')
            ->with(
                'https://erp.example.com/inbound',
                self::callback(static function (array $payload): bool {
                    return $payload['event'] === 'order_placed' && $payload['campaign_id'] === 7;
                }),
                self::callback(function (array $headers): bool {
                    return isset($headers[WebhookSignatureValidator::SIGNATURE_HEADER])
                        && str_starts_with($headers[WebhookSignatureValidator::SIGNATURE_HEADER], 'sha256=');
                }),
                'Ordo webhook',
                [],
                '93.184.216.34'
            )
            ->willReturn([]);

        $context = ['trigger_event' => 'order_placed', 'campaign_id' => 7, 'customer_id' => 42];
        $this->makeAction()->execute($context, []);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testEventParamOverridesTriggerEvent(): void
    {
        $this->jsonApiClient->expects(self::once())
            ->method('postJson')
            ->with(
                self::anything(),
                self::callback(static fn (array $payload): bool => $payload['event'] === 'custom_event'),
                self::anything(),
                self::anything(),
                self::anything(),
                self::anything()
            )
            ->willReturn([]);

        $context = ['trigger_event' => 'order_placed'];
        $this->makeAction()->execute($context, ['event' => 'custom_event']);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testSkippedWhenWebhooksDisabled(): void
    {
        $this->config = $this->createMock(Config::class);
        $this->config->method('isWebhookEnabled')->willReturn(false);
        $this->jsonApiClient->expects(self::never())->method('postJson');

        $context = ['trigger_event' => 'order_placed'];
        $this->makeAction()->execute($context, []);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testSkippedWhenNoOutboundUrlConfigured(): void
    {
        $this->config = $this->createMock(Config::class);
        $this->config->method('isWebhookEnabled')->willReturn(true);
        $this->config->method('getWebhookOutboundUrl')->willReturn('');
        $this->jsonApiClient->expects(self::never())->method('postJson');

        $context = ['trigger_event' => 'order_placed'];
        $this->makeAction()->execute($context, []);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testSkippedWhenNoOutboundSecretConfigured(): void
    {
        $this->config = $this->createMock(Config::class);
        $this->config->method('isWebhookEnabled')->willReturn(true);
        $this->config->method('getWebhookOutboundUrl')->willReturn('https://erp.example.com/inbound');
        $this->config->method('getWebhookOutboundSecret')->willReturn('');
        $this->jsonApiClient->expects(self::never())->method('postJson');

        $context = ['trigger_event' => 'order_placed'];
        $this->makeAction()->execute($context, []);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testSkippedWhenOutboundUrlFailsSsrfValidation(): void
    {
        $this->endpointValidator = $this->createMock(PushEndpointValidator::class);
        $this->endpointValidator->method('resolvePinnedIp')->willReturn(null);
        $this->jsonApiClient->expects(self::never())->method('postJson');

        $context = ['trigger_event' => 'order_placed'];
        $this->makeAction()->execute($context, []);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testPinsTheValidatedIpOnTheRealRequest(): void
    {
        $this->endpointValidator = $this->createMock(PushEndpointValidator::class);
        $this->endpointValidator->expects(self::once())
            ->method('resolvePinnedIp')
            ->with('https://erp.example.com/inbound')
            ->willReturn('203.0.113.7');
        $this->jsonApiClient->expects(self::once())
            ->method('postJson')
            ->with(
                self::anything(),
                self::anything(),
                self::anything(),
                self::anything(),
                self::anything(),
                '203.0.113.7'
            )
            ->willReturn([]);

        $context = ['trigger_event' => 'order_placed'];
        $this->makeAction()->execute($context, []);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testFailureEnqueuesRetryInsteadOfThrowing(): void
    {
        $this->jsonApiClient->method('postJson')->willThrowException(new RuntimeException('boom'));
        $this->messageSendRetryQueue->expects(self::once())
            ->method('enqueue')
            ->with('send_webhook', self::isArray(), self::isArray(), self::isInstanceOf(RuntimeException::class));

        $context = ['trigger_event' => 'order_placed'];
        $this->makeAction()->execute($context, []);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testRetryAttemptRethrowsInsteadOfReenqueuing(): void
    {
        $this->jsonApiClient->method('postJson')->willThrowException(new RuntimeException('boom'));
        $this->messageSendRetryQueue->expects(self::never())->method('enqueue');

        $context = [
            'trigger_event' => 'order_placed',
            MessageSendRetryQueue::RETRY_CONTEXT_FLAG => true,
        ];

        $this->expectException(RuntimeException::class);
        $this->makeAction()->execute($context, []);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testTransientFailureIsRetriedAndEventuallySucceeds(): void
    {
        $calls = 0;
        $this->jsonApiClient->method('postJson')->willReturnCallback(function () use (&$calls): array {
            $calls++;
            if ($calls < 2) {
                throw new RuntimeException('temporary');
            }
            return [];
        });
        $this->messageSendRetryQueue->expects(self::never())->method('enqueue');

        $context = ['trigger_event' => 'order_placed'];
        $this->makeAction()->execute($context, []);

        self::assertSame(2, $calls);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetParamFieldsListsEvent(): void
    {
        self::assertSame(['event'], array_column($this->makeAction()->getParamFields(), 'name'));
    }
}
