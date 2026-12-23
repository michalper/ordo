<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\CustomerInterfaceFactory;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\ObjectManagerInterface;
use Magento\Store\Model\StoreManagerInterface;
use Ordo\Automation\Model\Campaign;
use Ordo\Automation\Model\Campaign\CampaignSaveProcessor;
use Ordo\Automation\Model\CampaignFactory;
use Ordo\Automation\Model\CustomerTagManager;
use Ordo\Automation\Model\Queue\CampaignDispatchConsumer;
use Ordo\Automation\Model\Queue\CampaignDispatchPublisher;
use Ordo\Automation\Model\ResourceModel\Campaign as CampaignResource;
use Ordo\Automation\Model\ResourceModel\Segment as SegmentResource;
use Ordo\Automation\Model\ResourceModel\Segment\Condition as SegmentConditionResource;
use Ordo\Automation\Model\Segment\AudienceSizeRecountState;
use Ordo\Automation\Model\Segment\SegmentAudienceSizeRecalculator;
use Ordo\Automation\Model\Segment\SegmentMemberResolver;
use Ordo\Automation\Model\Segment\SegmentMemberStore;
use Ordo\Automation\Model\Segment\SegmentSaveProcessor;
use Ordo\Automation\Model\SegmentConditionFactory;
use Ordo\Automation\Model\SegmentFactory;
use PHPUnit\Framework\TestCase;

/**
 * The segment_joined and segment_left triggers (docs/adr/0156) on a real segment: recount, the message on
 * the bulk queue, the campaign saved the way the admin form saves it, and its add_tag action.
 *
 * Run from the Magento root: vendor/bin/phpunit --bootstrap app/bootstrap.php
 * vendor/michalper/ordo/Test/Integration/SegmentChangeTriggersTest.php
 */
class SegmentChangeTriggersTest extends TestCase
{
    private static ObjectManagerInterface $objectManager;

    /** @var int[] */
    private array $campaignIds = [];

    /** @var int[] */
    private array $segmentIds = [];

    /** @var int[] */
    private array $customerIds = [];

    private int $lastMessageId = 0;

    public static function setUpBeforeClass(): void
    {
        require_once BP . '/app/bootstrap.php';
        $bootstrap = Bootstrap::create(BP, $_SERVER);
        self::$objectManager = $bootstrap->getObjectManager();
        self::$objectManager->get(\Magento\Framework\App\State::class)->setAreaCode('adminhtml');
        self::$objectManager->get(\Magento\Framework\Registry::class)->register('isSecureArea', true);
    }

    protected function setUp(): void
    {
        $this->lastMessageId = $this->lastMessageId();
    }

    protected function tearDown(): void
    {
        $resource = self::$objectManager->get(ResourceConnection::class);
        $resource->getConnection()->delete($resource->getTableName('queue_message'), [
            'id > ?' => $this->lastMessageId,
            'topic_name = ?' => CampaignDispatchPublisher::BULK_TOPIC,
            'body LIKE ?' => '%"trigger_event":"segment_%',
        ]);

        $segmentFactory = self::$objectManager->get(SegmentFactory::class);
        $segmentResource = self::$objectManager->get(SegmentResource::class);
        foreach ($this->segmentIds as $segmentId) {
            /** @var \Ordo\Automation\Model\Segment $segment */
            $segment = $segmentFactory->create();
            $segmentResource->load($segment, $segmentId);
            if ($segment->getEntityId()) {
                $segmentResource->delete($segment);
            }
        }
        $this->segmentIds = [];

        $campaignResource = self::$objectManager->get(CampaignResource::class);
        $campaignFactory = self::$objectManager->get(CampaignFactory::class);
        foreach ($this->campaignIds as $campaignId) {
            /** @var Campaign $campaign */
            $campaign = $campaignFactory->create();
            $campaignResource->load($campaign, $campaignId);
            if ($campaign->getId()) {
                $campaignResource->delete($campaign);
            }
        }
        $this->campaignIds = [];

        $customerRepository = self::$objectManager->get(CustomerRepositoryInterface::class);
        foreach ($this->customerIds as $customerId) {
            try {
                $customerRepository->deleteById($customerId);
            } catch (\Throwable $e) {
                // Best-effort cleanup only.
            }
        }
        $this->customerIds = [];
    }

    private function createTagSegment(string $tag): int
    {
        $segmentFactory = self::$objectManager->get(SegmentFactory::class);
        $segmentResource = self::$objectManager->get(SegmentResource::class);

        /** @var \Ordo\Automation\Model\Segment $segment */
        $segment = $segmentFactory->create();
        $segment->setData(['name' => 'Segment change test ' . uniqid('', true), 'enabled' => true]);
        $segmentResource->save($segment);
        $segmentId = (int) $segment->getEntityId();
        $this->segmentIds[] = $segmentId;

        $conditionFactory = self::$objectManager->get(SegmentConditionFactory::class);
        $conditionResource = self::$objectManager->get(SegmentConditionResource::class);
        $condition = $conditionFactory->create();
        $condition->setSegmentId($segmentId);
        $condition->setType('tag');
        $condition->setParamsJson(json_encode(['tags' => [$tag]]));
        $condition->setSortOrder(0);
        $conditionResource->save($condition);

        return $segmentId;
    }

    private function createCustomer(): int
    {
        $customerRepository = self::$objectManager->get(CustomerRepositoryInterface::class);
        $customerFactory = self::$objectManager->get(CustomerInterfaceFactory::class);
        $storeManager = self::$objectManager->get(StoreManagerInterface::class);

        $customer = $customerFactory->create();
        $customer->setEmail('ordo-segment-change-test-' . uniqid('', true) . '@example.test');
        $customer->setFirstname('Segment');
        $customer->setLastname('Change');
        $customer->setWebsiteId((int) $storeManager->getWebsite()->getId());
        $saved = $customerRepository->save($customer);
        $customerId = (int) $saved->getId();
        $this->customerIds[] = $customerId;

        return $customerId;
    }

    private function lastMessageId(): int
    {
        $resource = self::$objectManager->get(ResourceConnection::class);

        return (int) $resource->getConnection()->fetchOne(
            $resource->getConnection()->select()->from($resource->getTableName('queue_message'), ['MAX(id)'])
        );
    }

    private function createCampaign(string $trigger, int $segmentId, string $tag): void
    {
        $this->campaignIds[] = (int) self::$objectManager->get(CampaignSaveProcessor::class)->process([
            'name' => 'Segment change test ' . uniqid('', true),
            'enabled' => 1,
            'triggers' => ['triggers' => [['trigger_event' => $trigger, 'segment_id' => (string) $segmentId]]],
            'actions' => ['actions' => [['type' => 'add_tag', 'tags' => (string) json_encode([$tag])]]],
        ])->getEntityId();
    }

    /**
     * Counts the segment and delivers what the count put on the bulk queue.
     *
     * @return string[] the triggers that were put there
     */
    private function recount(int $segmentId): array
    {
        $after = $this->lastMessageId();
        $resource = self::$objectManager->get(ResourceConnection::class);
        // A segment counted moments ago isn't counted again, so the last count is made an old one.
        $resource->getConnection()->update(
            $resource->getTableName('ordo_segment'),
            ['audience_size_computed_at' => '2026-01-01 00:00:00'],
            ['entity_id = ?' => $segmentId]
        );
        self::$objectManager->get(AudienceSizeRecountState::class)->requestRecount($segmentId);
        self::assertNotNull(
            self::$objectManager->get(SegmentAudienceSizeRecalculator::class)->recalculateQueued($segmentId)
        );

        $bodies = $resource->getConnection()->fetchCol(
            $resource->getConnection()->select()
                ->from($resource->getTableName('queue_message'), ['body'])
                ->where('id > ?', $after)
                ->where('topic_name = ?', CampaignDispatchPublisher::BULK_TOPIC)
                ->order('id ASC')
        );
        $triggers = [];
        foreach ($bodies as $body) {
            // The queue stores a string message as a JSON string.
            $message = json_decode((string) $body, true);
            $message = is_string($message) ? $message : (string) $body;
            $triggers[] = json_decode($message, true)['trigger_event'];
            self::$objectManager->get(CampaignDispatchConsumer::class)->executeBulk($message);
        }

        return $triggers;
    }

    public function testACampaignStartsForWhoJoinedAndWhoLeftSinceThePreviousCount(): void
    {
        $member = 'segment-change-member-' . uniqid('', true);
        $tagManager = self::$objectManager->get(CustomerTagManager::class);
        $early = $this->createCustomer();
        $late = $this->createCustomer();
        $tagManager->addTag($early, $member);
        $segmentId = $this->createTagSegment($member);
        $otherSegmentId = $this->createTagSegment('segment-change-nobody');
        $this->createCampaign('segment_joined', $segmentId, 'segment_change_joined');
        $this->createCampaign('segment_left', $segmentId, 'segment_change_left');
        $this->createCampaign('segment_joined', $otherSegmentId, 'segment_change_other');
        $tagged = static fn (string $tag): array => $tagManager->getCustomerIdsWithTagFromSet([$early, $late], $tag);

        self::assertSame([], $this->recount($segmentId), 'the first count starts nothing');

        $tagManager->addTag($late, $member);
        self::assertSame(['segment_joined'], $this->recount($segmentId));
        self::assertEquals([$late], $tagged('segment_change_joined'));

        $tagManager->removeTag($early, $member);
        self::assertSame(['segment_left'], $this->recount($segmentId));
        self::assertEquals([$early], $tagged('segment_change_left'));

        self::assertSame([], $this->recount($segmentId), 'nothing changed');
        self::assertSame([], $tagged('segment_change_other'));
    }

    /**
     * An admin saves the segment with other conditions while it is being counted. Nobody joined or
     * left: the list of the old conditions must not be kept as the one to compare with.
     */
    public function testEditingASegmentWhileItIsBeingCountedStartsNothing(): void
    {
        $old = 'segment-change-old-' . uniqid('', true);
        $new = 'segment-change-new-' . uniqid('', true);
        $tagManager = self::$objectManager->get(CustomerTagManager::class);
        $first = $this->createCustomer();
        $second = $this->createCustomer();
        $tagManager->addTag($first, $old);
        $tagManager->addTag($second, $new);
        $segmentId = $this->createTagSegment($old);
        $this->createCampaign('segment_joined', $segmentId, 'segment_change_joined');
        $this->createCampaign('segment_left', $segmentId, 'segment_change_left');

        $resolver = self::$objectManager->get(SegmentMemberResolver::class);
        $counts = 0;
        $editedMeanwhile = $this->createStub(SegmentMemberResolver::class);
        $editedMeanwhile->method('getMatchingCustomerIds')->willReturnCallback(
            static function (int $id) use ($resolver, $new, &$counts): array {
                $customerIds = $resolver->getMatchingCustomerIds($id);
                if (++$counts === 1) {
                    self::$objectManager->get(SegmentSaveProcessor::class)->process([
                        'entity_id' => $id,
                        'name' => 'Segment change test edited',
                        'enabled' => 1,
                        'condition_logic' => 'all',
                        'conditions' => ['conditions' => [['type' => 'tag', 'tags' => (string) json_encode([$new])]]],
                    ]);
                }

                return $customerIds;
            }
        );
        $recalculator = self::$objectManager->create(
            SegmentAudienceSizeRecalculator::class,
            ['segmentMemberResolver' => $editedMeanwhile]
        );

        self::$objectManager->get(AudienceSizeRecountState::class)->requestRecount($segmentId);
        self::assertSame(1, $recalculator->recalculateQueued($segmentId));
        self::assertSame(2, $counts, 'counted again with the new conditions');
        self::assertSame(
            [$second],
            self::$objectManager->get(SegmentMemberStore::class)->fetchCustomerIds($segmentId)
        );
        self::assertSame([], $this->recount($segmentId), 'an edit is not a customer joining or leaving');
    }
}
