<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Controller\Webhook;

use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Exception\NoSuchEntityException;
use Ordo\Automation\Api\Data\CampaignTriggerInterface;
use Ordo\Automation\Controller\Webhook\Receive;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\Queue\CampaignDispatchPublisher;
use Ordo\Automation\Model\Webhook\WebhookSignatureValidator;
use Ordo\Automation\Test\Unit\Controller\AbstractFrontendActionTestCase;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Uses a real WebhookSignatureValidator (real HMAC-SHA256), same reasoning as WhatsApp\WebhookTest,
 * so the signature-rejection tests prove the controller's actual verification call site works,
 * not just a mocked stand-in.
 */
class ReceiveTest extends AbstractFrontendActionTestCase
{
    private const string SECRET = 'inbound-secret';

    private JsonFactory $resultJsonFactory;
    private Config $config;
    private CampaignDispatchPublisher&\PHPUnit\Framework\MockObject\MockObject $campaignDispatchPublisher;
    private CustomerRepositoryInterface $customerRepository;
    private LoggerInterface $logger;
    private Json $jsonResult;

    protected function setUp(): void
    {
        $this->resultJsonFactory = $this->createStub(JsonFactory::class);
        $this->config = $this->createStub(Config::class);
        $this->config->method('isWebhookEnabled')->willReturn(true);
        $this->config->method('getWebhookInboundSecret')->willReturn(self::SECRET);
        $this->campaignDispatchPublisher = $this->createMock(CampaignDispatchPublisher::class);
        $this->customerRepository = $this->createStub(CustomerRepositoryInterface::class);
        $this->customerRepository->method('getById')->willReturnCallback(
            fn (int $id): CustomerInterface => $id === 7 ? $this->customer(7) : throw new NoSuchEntityException()
        );
        $this->customerRepository->method('get')->willReturnCallback(
            fn (string $email): CustomerInterface => $email === 'known@example.com'
                ? $this->customer(8)
                : throw new NoSuchEntityException()
        );
        $this->logger = $this->createMock(LoggerInterface::class);

        $this->jsonResult = $this->createMock(Json::class);
        $this->jsonResult->method('setData')->willReturnSelf();
        $this->jsonResult->method('setHttpResponseCode')->willReturnSelf();
        $this->resultJsonFactory->method('create')->willReturn($this->jsonResult);
    }

    private function makeController(): Receive
    {
        return new Receive(
            $this->makeContext(),
            $this->resultJsonFactory,
            $this->config,
            new WebhookSignatureValidator(),
            $this->campaignDispatchPublisher,
            $this->customerRepository,
            $this->logger
        );
    }

    private function signatureFor(string $rawBody): string
    {
        return 'sha256=' . hash_hmac('sha256', $rawBody, self::SECRET);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testValidSignatureDispatchesTheWebhookReceivedTrigger(): void
    {
        $controller = $this->makeController();
        $rawBody = '{"order_id":"ext-123"}';
        $this->request->method('getHeader')->willReturn($this->signatureFor($rawBody));
        $this->request->method('getContent')->willReturn($rawBody);

        $this->campaignDispatchPublisher->expects(self::once())
            ->method('publish')
            ->with(
                CampaignTriggerInterface::TRIGGER_WEBHOOK_RECEIVED,
                ['webhook_payload' => ['order_id' => 'ext-123']]
            );

        $this->jsonResult->expects(self::once())->method('setData')->with(['ok' => true])->willReturnSelf();

        $controller->execute();
    }

    private function customer(int $id): CustomerInterface
    {
        $customer = $this->createStub(CustomerInterface::class);
        $customer->method('getId')->willReturn($id);

        return $customer;
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, int> $customerContext
     */
    #[DataProvider('customerPayloads')]
    #[AllowMockObjectsWithoutExpectations]
    public function testACustomerNamedInThePayloadIsPutInTheContext(array $payload, array $customerContext): void
    {
        $controller = $this->makeController();
        $rawBody = (string) json_encode($payload);
        $this->request->method('getHeader')->willReturn($this->signatureFor($rawBody));
        $this->request->method('getContent')->willReturn($rawBody);

        $this->campaignDispatchPublisher->expects(self::once())
            ->method('publish')
            ->with(
                CampaignTriggerInterface::TRIGGER_WEBHOOK_RECEIVED,
                ['webhook_payload' => $payload] + $customerContext
            );

        $controller->execute();
    }

    /**
     * @return array<string, array{array<string, mixed>, array<string, int>}>
     */
    public static function customerPayloads(): array
    {
        return [
            'id' => [['customer_id' => 7], ['customer_id' => 7]],
            'id as text' => [['customer_id' => '7'], ['customer_id' => 7]],
            'id wins over email' => [['customer_id' => 7, 'email' => 'known@example.com'], ['customer_id' => 7]],
            'unknown id, known email' => [
                ['customer_id' => 99, 'customer_email' => 'known@example.com'],
                ['customer_id' => 8],
            ],
            'email' => [['email' => 'known@example.com'], ['customer_id' => 8]],
            'unknown customer_email, known email' => [
                ['customer_email' => 'x@example.com', 'email' => 'known@example.com'],
                ['customer_id' => 8],
            ],
            'unknown customer' => [['customer_id' => 99, 'email' => 'x@example.com'], []],
            'unusable values' => [
                ['customer_id' => 'ERP-7', 'customer_email' => ['known@example.com'], 'email' => ''],
                [],
            ],
        ];
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testInvalidSignatureIsRejectedWithoutDispatching(): void
    {
        $controller = $this->makeController();
        $this->request->method('getHeader')->willReturn('sha256=' . str_repeat('0', 64));
        $this->request->method('getContent')->willReturn('{"order_id":"ext-123"}');

        $this->campaignDispatchPublisher->expects(self::never())->method('publish');
        $this->jsonResult->expects(self::once())->method('setHttpResponseCode')->with(401)->willReturnSelf();
        $this->jsonResult->expects(self::once())->method('setData')->with(['ok' => false])->willReturnSelf();

        $controller->execute();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testMissingSignatureHeaderIsRejected(): void
    {
        $controller = $this->makeController();
        $this->request->method('getHeader')->willReturn(null);
        $this->request->method('getContent')->willReturn('{"order_id":"ext-123"}');

        $this->campaignDispatchPublisher->expects(self::never())->method('publish');
        $this->jsonResult->expects(self::once())->method('setHttpResponseCode')->with(401)->willReturnSelf();

        $controller->execute();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testDisabledConfigReturns404WithoutCheckingSignature(): void
    {
        $this->config = $this->createStub(Config::class);
        $this->config->method('isWebhookEnabled')->willReturn(false);
        $controller = $this->makeController();

        $this->campaignDispatchPublisher->expects(self::never())->method('publish');
        $this->jsonResult->expects(self::once())->method('setHttpResponseCode')->with(404)->willReturnSelf();

        $controller->execute();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testInvalidJsonPayloadIsRejectedAfterAValidSignature(): void
    {
        $controller = $this->makeController();
        $rawBody = 'not json';
        $this->request->method('getHeader')->willReturn($this->signatureFor($rawBody));
        $this->request->method('getContent')->willReturn($rawBody);

        $this->campaignDispatchPublisher->expects(self::never())->method('publish');
        $this->jsonResult->expects(self::once())
            ->method('setData')
            ->with(['ok' => false, 'reason' => 'invalid_payload'])
            ->willReturnSelf();

        $controller->execute();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testDispatchFailureReturns500(): void
    {
        $controller = $this->makeController();
        $rawBody = '{"order_id":"ext-123"}';
        $this->request->method('getHeader')->willReturn($this->signatureFor($rawBody));
        $this->request->method('getContent')->willReturn($rawBody);

        $this->campaignDispatchPublisher->method('publish')->willThrowException(new RuntimeException('db down'));
        $this->jsonResult->expects(self::once())->method('setHttpResponseCode')->with(500)->willReturnSelf();

        $controller->execute();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCreateCsrfValidationExceptionReturnsNull(): void
    {
        $controller = $this->makeController();
        self::assertNull($controller->createCsrfValidationException($this->request));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testValidateForCsrfReturnsTrue(): void
    {
        $controller = $this->makeController();
        self::assertTrue($controller->validateForCsrf($this->request));
    }
}
