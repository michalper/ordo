<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\CustomerInterfaceFactory;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\CacheInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\ObjectManagerInterface;
use Magento\Framework\Registry;
use Magento\Framework\Serialize\SerializerInterface;
use Magento\Store\Model\StoreManagerInterface;
use Ordo\Automation\Model\CampaignActionFactory;
use Ordo\Automation\Model\CampaignDispatcher;
use Ordo\Automation\Model\CampaignFactory;
use Ordo\Automation\Model\CampaignTriggerFactory;
use Ordo\Automation\Model\CustomerTagManager;
use Ordo\Automation\Model\Queue\CampaignDispatchConsumer;
use Ordo\Automation\Model\Queue\CampaignDispatchPublisher;
use Ordo\Automation\Model\ResourceModel\Campaign as CampaignResource;
use Ordo\Automation\Model\ResourceModel\Campaign\Action as CampaignActionResource;
use Ordo\Automation\Model\ResourceModel\Campaign\Trigger as CampaignTriggerResource;
use PHPUnit\Framework\TestCase;

/**
 * The queue consumer is a long-lived process that handles thousands of messages per run. A
 * trigger caused by a message's own action - add_tag firing tag_added - must reach the queue as
 * soon as that message is done, not when the consumer process eventually exits.
 *
 * One real consumer instance handles two messages in a row, with real DI, the real dispatcher,
 * the real add_tag action, the real ordo_customer_tag_added event, the real tag_added observer and
 * the real (database) queue - the test reads queue_message to see what was enqueued, and when.
 * Stop the persistent consumers first (AGENTS.md), or one of them may take the message.
 *
 * Run from the Magento root: vendor/bin/phpunit --bootstrap app/bootstrap.php
 * vendor/michalper/ordo/Test/Integration/CampaignChainedTriggerPublishTest.php
 */
class CampaignChainedTriggerPublishTest extends TestCase
{
    private static ObjectManagerInterface $objectManager;

    private ?int $campaignId = null;
    private ?int $customerId = null;
    private ?string $tag = null;

    public static function setUpBeforeClass(): void
    {
        require_once BP . '/app/bootstrap.php';
        $bootstrap = Bootstrap::create(BP, $_SERVER);
        self::$objectManager = $bootstrap->getObjectManager();
        self::$objectManager->get(\Magento\Framework\App\State::class)->setAreaCode('crontab');
        self::$objectManager->get(Registry::class)->register('isSecureArea', true);
    }

    protected function tearDown(): void
    {
        if ($this->customerId !== null && $this->tag !== null) {
            self::$objectManager->get(CustomerTagManager::class)->removeTag($this->customerId, $this->tag);
            // removeTag() fires no trigger, so this only removes what the test itself enqueued.
            $resource = self::$objectManager->get(ResourceConnection::class);
            $resource->getConnection()->delete(
                $resource->getTableName('queue_message'),
                ['id IN (?)' => $this->chainedMessageIds() ?: [0]]
            );
        }

        if ($this->campaignId !== null) {
            $campaignResource = self::$objectManager->get(CampaignResource::class);
            $campaign = self::$objectManager->get(CampaignFactory::class)->create();
            $campaignResource->load($campaign, $this->campaignId);
            if ($campaign->getEntityId()) {
                $campaignResource->delete($campaign);
            }
            $this->campaignId = null;
        }

        if ($this->customerId !== null) {
            try {
                self::$objectManager->get(CustomerRepositoryInterface::class)->deleteById($this->customerId);
            } catch (\Throwable) {
                // Best-effort cleanup only.
            }
            $this->customerId = null;
        }
    }

    public function testChainedTriggerIsPublishedRightAfterTheMessageThatCausedIt(): void
    {
        $this->createCustomer();
        $startTrigger = 'itest_chain_start_' . uniqid();
        $this->tag = 'itest-chain-' . uniqid();
        $this->createAddTagCampaign($startTrigger, $this->tag);

        $consumer = self::$objectManager->create(CampaignDispatchConsumer::class);
        $serializer = self::$objectManager->get(SerializerInterface::class);

        $consumer->execute($serializer->serialize([
            'trigger_event' => $startTrigger,
            'context' => ['customer_id' => $this->customerId],
        ]));

        self::assertTrue(
            self::$objectManager->get(CustomerTagManager::class)->hasTag((int) $this->customerId, $this->tag),
            'sanity check: the first message must have run the add_tag action'
        );
        self::assertCount(
            1,
            $this->chainedMessageIds(),
            'The tag_added trigger must be on the queue as soon as the first message is done.'
        );

        // A second message on the same consumer instance must not enqueue the first one's
        // chained trigger again.
        $consumer->execute($serializer->serialize([
            'trigger_event' => 'itest_chain_nothing_' . uniqid(),
            'context' => ['customer_id' => $this->customerId],
        ]));
        self::assertCount(1, $this->chainedMessageIds());
    }

    /**
     * @return int[] ids of queued tag_added messages for this test's customer and tag
     */
    private function chainedMessageIds(): array
    {
        $resource = self::$objectManager->get(ResourceConnection::class);
        $connection = $resource->getConnection();
        $serializer = self::$objectManager->get(SerializerInterface::class);

        $rows = $connection->fetchPairs(
            $connection->select()
                ->from($resource->getTableName('queue_message'), ['id', 'body'])
                ->where('topic_name = ?', CampaignDispatchPublisher::TOPIC)
                ->where('body LIKE ?', '%' . $this->tag . '%')
        );

        $ids = [];
        foreach ($rows as $id => $body) {
            // The DB queue stores the publisher's payload JSON-encoded once more.
            $payload = $serializer->unserialize((string) $serializer->unserialize((string) $body));
            if (($payload['trigger_event'] ?? null) === 'tag_added'
                && ($payload['context'] ?? null) === ['customer_id' => $this->customerId, 'tag' => $this->tag]
            ) {
                $ids[] = (int) $id;
            }
        }

        return $ids;
    }

    private function createCustomer(): void
    {
        $customer = self::$objectManager->get(CustomerInterfaceFactory::class)->create();
        $customer->setEmail('ordo-chain-test-' . uniqid('', true) . '@example.test');
        $customer->setFirstname('Chain');
        $customer->setLastname('Test');
        $customer->setWebsiteId((int) self::$objectManager->get(StoreManagerInterface::class)->getWebsite()->getId());
        $this->customerId = (int) self::$objectManager->get(CustomerRepositoryInterface::class)
            ->save($customer)->getId();
    }

    private function createAddTagCampaign(string $triggerEvent, string $tag): void
    {
        $campaignResource = self::$objectManager->get(CampaignResource::class);
        $campaign = self::$objectManager->get(CampaignFactory::class)->create();
        $campaign->setName('Chained trigger test ' . uniqid('', true));
        $campaign->setEnabled(true);
        $campaignResource->save($campaign);
        $this->campaignId = (int) $campaign->getEntityId();

        // tag_added as well: that trigger is queued only when an enabled campaign listens for it.
        foreach ([$triggerEvent, 'tag_added'] as $event) {
            $trigger = self::$objectManager->get(CampaignTriggerFactory::class)->create();
            $trigger->setData(['campaign_id' => $this->campaignId, 'trigger_event' => $event]);
            self::$objectManager->get(CampaignTriggerResource::class)->save($trigger);
        }

        $action = self::$objectManager->get(CampaignActionFactory::class)->create();
        $action->setData([
            'campaign_id' => $this->campaignId,
            'type' => 'add_tag',
            'params' => json_encode(['tags' => [$tag]]),
            'sort_order' => 0,
            'delay_minutes' => 0,
        ]);
        self::$objectManager->get(CampaignActionResource::class)->save($action);

        self::$objectManager->get(CacheInterface::class)->clean([CampaignDispatcher::CACHE_TAG]);
    }
}
