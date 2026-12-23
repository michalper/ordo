<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Framework\App\Action\Context;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\Request\Http;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\ObjectManagerInterface;
use Magento\Store\Model\StoreManagerInterface;
use Ordo\Automation\Controller\Webhook\Receive;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\Queue\CampaignDispatchPublisher;
use Ordo\Automation\Model\Webhook\WebhookSignatureValidator;
use PHPUnit\Framework\TestCase;

/**
 * A signed webhook that names a real customer puts that customer in the context of the campaign.
 * It used to carry only the payload, so no step could reach anybody. Rolled back; nothing is queued.
 *
 * Run from the Magento root: vendor/bin/phpunit --bootstrap app/bootstrap.php
 * vendor/michalper/ordo/Test/Integration/WebhookTriggerReachesCustomerTest.php
 */
class WebhookTriggerReachesCustomerTest extends TestCase
{
    private const string SECRET = 'webhook-trigger-test';

    private static ObjectManagerInterface $objectManager;

    private AdapterInterface $connection;
    private int $customerId;
    private string $email;

    public static function setUpBeforeClass(): void
    {
        require_once BP . '/app/bootstrap.php';
        self::$objectManager = Bootstrap::create(BP, $_SERVER)->getObjectManager();
        self::$objectManager->get(\Magento\Framework\App\State::class)->setAreaCode('frontend');
    }

    protected function setUp(): void
    {
        $resource = self::$objectManager->get(ResourceConnection::class);
        $this->connection = $resource->getConnection();
        $this->connection->beginTransaction();

        $store = self::$objectManager->get(StoreManagerInterface::class)->getDefaultStoreView();
        $this->email = uniqid('ordo-webhook-', true) . '@example.test';
        // Inserted directly: saving through the repository would send the welcome email.
        $this->connection->insert($resource->getTableName('customer_entity'), [
            'website_id' => $store->getWebsiteId(),
            'store_id' => $store->getId(),
            'group_id' => 1,
            'email' => $this->email,
            'firstname' => 'Webhook',
            'lastname' => 'Test',
        ]);
        $this->customerId = (int) $this->connection->lastInsertId();
    }

    protected function tearDown(): void
    {
        $this->connection->rollBack();
    }

    public function testTheCustomerIsFoundByIdOrByEmail(): void
    {
        $byId = ['customer_id' => $this->customerId];
        $byEmail = ['email' => $this->email];

        self::assertSame(['webhook_payload' => $byId, 'customer_id' => $this->customerId], $this->receive($byId));
        self::assertSame(['webhook_payload' => $byEmail, 'customer_id' => $this->customerId], $this->receive($byEmail));
    }

    public function testAnUnknownCustomerLeavesOnlyThePayload(): void
    {
        $payload = ['customer_id' => $this->customerId + 1000000, 'email' => 'missing-' . $this->email];

        self::assertSame(['webhook_payload' => $payload], $this->receive($payload));
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>|null the context handed to the campaign queue
     */
    private function receive(array $payload): ?array
    {
        $body = (string) json_encode($payload);
        $request = self::$objectManager->create(Http::class);
        $request->setContent($body);
        $request->getHeaders()->addHeaderLine(
            WebhookSignatureValidator::SIGNATURE_HEADER,
            (new WebhookSignatureValidator())->sign(self::SECRET, $body)
        );

        $config = $this->createStub(Config::class);
        $config->method('isWebhookEnabled')->willReturn(true);
        $config->method('getWebhookInboundSecret')->willReturn(self::SECRET);

        $queued = null;
        $publisher = $this->createStub(CampaignDispatchPublisher::class);
        $publisher->method('publish')->willReturnCallback(
            static function (string $trigger, array $context) use (&$queued): void {
                $queued = $context;
            }
        );

        self::$objectManager->create(Receive::class, [
            'context' => self::$objectManager->create(Context::class, ['request' => $request]),
            'config' => $config,
            'campaignDispatchPublisher' => $publisher,
        ])->execute();

        return $queued;
    }
}
