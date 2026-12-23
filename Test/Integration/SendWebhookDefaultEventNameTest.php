<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\CacheInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\ObjectManagerInterface;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\Campaign\Action\OutboundConversionApiSender;
use Ordo\Automation\Model\Campaign\Action\SendWebhook;
use Ordo\Automation\Model\Campaign\ActionPool;
use Ordo\Automation\Model\CampaignDispatcher;
use Ordo\Automation\Model\Push\PushEndpointValidator;
use PHPUnit\Framework\TestCase;

/**
 * A "Send Webhook" step with no event name of its own reports the trigger that fired, for a
 * campaign read from the database. Rolled back; the HTTP call is a stub.
 *
 * Run from the Magento root: vendor/bin/phpunit --bootstrap app/bootstrap.php
 * vendor/michalper/ordo/Test/Integration/SendWebhookDefaultEventNameTest.php
 */
class SendWebhookDefaultEventNameTest extends TestCase
{
    private static ObjectManagerInterface $objectManager;

    private ResourceConnection $resource;
    private AdapterInterface $connection;

    public static function setUpBeforeClass(): void
    {
        require_once BP . '/app/bootstrap.php';
        self::$objectManager = Bootstrap::create(BP, $_SERVER)->getObjectManager();
    }

    protected function setUp(): void
    {
        $this->resource = self::$objectManager->get(ResourceConnection::class);
        $this->connection = $this->resource->getConnection();
        $this->connection->beginTransaction();
        // Only this test's campaign may run.
        $this->connection->update($this->resource->getTableName('ordo_campaign'), ['enabled' => 0]);
    }

    protected function tearDown(): void
    {
        $this->connection->rollBack();
    }

    public function testABlankEventNameIsTheTriggerThatFired(): void
    {
        $campaignId = $this->insert('ordo_campaign', ['name' => 'Webhook event name', 'enabled' => 1]);
        $this->insert('ordo_campaign_trigger', ['campaign_id' => $campaignId, 'trigger_event' => 'order_shipped']);
        $this->insert('ordo_campaign_action', [
            'campaign_id' => $campaignId,
            'type' => 'send_webhook',
            'params' => '{"event":""}',
        ]);

        $config = $this->createStub(Config::class);
        $config->method('isWebhookEnabled')->willReturn(true);
        $config->method('getWebhookOutboundUrl')->willReturn('https://erp.example.com/inbound');
        $config->method('getWebhookOutboundSecret')->willReturn('secret');
        $endpointValidator = $this->createStub(PushEndpointValidator::class);
        $endpointValidator->method('resolvePinnedIp')->willReturn('93.184.216.34');

        $events = [];
        $sender = $this->createStub(OutboundConversionApiSender::class);
        $sender->method('send')->willReturnCallback(
            static function (
                string $actionType,
                string $rateLimitChannel,
                float $maxRequestsPerSecond,
                string $url,
                array $payload
            ) use (&$events): void {
                $events[] = $payload['event'];
            }
        );

        $actionPool = $this->createStub(ActionPool::class);
        $actionPool->method('get')->willReturn(self::$objectManager->create(SendWebhook::class, [
            'config' => $config,
            'sender' => $sender,
            'endpointValidator' => $endpointValidator,
        ]));
        $cache = $this->createStub(CacheInterface::class);
        $cache->method('load')->willReturn(false);

        self::$objectManager->create(CampaignDispatcher::class, ['actionPool' => $actionPool, 'cache' => $cache])
            ->dispatch('order_shipped', []);

        self::assertSame(['order_shipped'], $events);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function insert(string $table, array $row): int
    {
        $this->connection->insert($this->resource->getTableName($table), $row);

        return (int) $this->connection->lastInsertId();
    }
}
