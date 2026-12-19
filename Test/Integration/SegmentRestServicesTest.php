<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\CustomerInterfaceFactory;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\ObjectManagerInterface;
use Magento\Framework\Registry;
use Magento\Store\Model\StoreManagerInterface;
use Ordo\Automation\Api\SegmentMembershipInterface;
use Ordo\Automation\Api\SegmentRepositoryInterface;
use Ordo\Automation\Model\Queue\SegmentAudienceSizePublisher;
use Ordo\Automation\Model\ResourceModel\Segment as SegmentResource;
use Ordo\Automation\Model\ResourceModel\Segment\Condition as SegmentConditionResource;
use Ordo\Automation\Model\Segment\SegmentAudienceSizeRecalculator;
use Ordo\Automation\Model\SegmentConditionFactory;
use Ordo\Automation\Model\SegmentFactory;
use PHPUnit\Framework\TestCase;

/**
 * The REST services for segments with real DI and a real segment: what an integration reads
 * through /V1/ordo/segments, /segments/:id/customers and /customers/:id/segments.
 */
class SegmentRestServicesTest extends TestCase
{
    private static ObjectManagerInterface $objectManager;

    /** @var int[] */
    private array $customerIds = [];

    private ?int $segmentId = null;

    public static function setUpBeforeClass(): void
    {
        require_once BP . '/app/bootstrap.php';
        self::$objectManager = Bootstrap::create(BP, $_SERVER)->getObjectManager();
        self::$objectManager->get(State::class)->setAreaCode('webapi_rest');
        self::$objectManager->get(Registry::class)->register('isSecureArea', true);
    }

    protected function tearDown(): void
    {
        if ($this->segmentId !== null) {
            $resourceConnection = self::$objectManager->get(ResourceConnection::class);
            $resourceConnection->getConnection()->delete($resourceConnection->getTableName('queue_message'), [
                'topic_name = ?' => SegmentAudienceSizePublisher::TOPIC,
                'body = ?' => json_encode((string) $this->segmentId),
            ]);
        }
        foreach ($this->customerIds as $customerId) {
            self::$objectManager->get(CustomerRepositoryInterface::class)->deleteById($customerId);
        }
        if ($this->segmentId !== null) {
            $segment = self::$objectManager->get(SegmentFactory::class)->create();
            $resource = self::$objectManager->get(SegmentResource::class);
            $resource->load($segment, $this->segmentId);
            $resource->delete($segment);
        }
    }

    public function testSegmentMembersAndACustomersSegmentsAgree(): void
    {
        $this->segmentId = $this->createSegmentOfCustomerGroup(2);
        $member = $this->createCustomer(2);
        $outsider = $this->createCustomer(1);
        $membership = self::$objectManager->get(SegmentMembershipInterface::class);

        // Members are served from the stored membership: before the first recount the call asks
        // to retry and queues that recount.
        try {
            $membership->getCustomerIds($this->segmentId);
            self::fail('Expected a LocalizedException before the first recount');
        } catch (LocalizedException) {
            // expected
        }
        self::assertNotNull(
            self::$objectManager->get(SegmentAudienceSizeRecalculator::class)->recalculateQueued($this->segmentId),
            'the REST call queued a recount for the consumer'
        );

        $members = $membership->getCustomerIds($this->segmentId, 5000, 1);
        self::assertSame(array_slice($members, 1, 1), $membership->getCustomerIds($this->segmentId, 1, 2), 'paged');
        self::assertContains($member, $members);
        self::assertNotContains($outsider, $members);
        self::assertContains($this->segmentId, $membership->getSegmentIds($member));
        self::assertNotContains($this->segmentId, $membership->getSegmentIds($outsider));

        $repository = self::$objectManager->get(SegmentRepositoryInterface::class);
        $criteria = self::$objectManager->get(SearchCriteriaBuilder::class)
            ->addFilter('entity_id', $this->segmentId)
            ->create();
        $items = $repository->getList($criteria)->getItems();
        self::assertCount(1, $items);
        self::assertSame($this->segmentId, array_values($items)[0]->getEntityId());

        $segment = self::$objectManager->get(SegmentFactory::class)->create();
        $resource = self::$objectManager->get(SegmentResource::class);
        $resource->load($segment, $this->segmentId);
        $segment->setEnabled(false);
        $resource->save($segment);

        self::assertFalse($repository->getById($this->segmentId)->isEnabled());
        self::assertSame([], $membership->getCustomerIds($this->segmentId));
        self::assertNotContains($this->segmentId, $membership->getSegmentIds($member));
    }

    private function createSegmentOfCustomerGroup(int $groupId): int
    {
        $segment = self::$objectManager->get(SegmentFactory::class)->create();
        $segment->setName('Ordo REST test segment ' . uniqid('', true));
        self::$objectManager->get(SegmentResource::class)->save($segment);
        $segmentId = (int) $segment->getEntityId();

        $condition = self::$objectManager->get(SegmentConditionFactory::class)->create();
        $condition->setData([
            'segment_id' => $segmentId,
            'type' => 'customer_group_is',
            'params' => json_encode(['group_id' => (string) $groupId]),
        ]);
        self::$objectManager->get(SegmentConditionResource::class)->save($condition);

        return $segmentId;
    }

    private function createCustomer(int $groupId): int
    {
        $customer = self::$objectManager->get(CustomerInterfaceFactory::class)->create();
        $customer->setEmail('ordo-rest-segment-test-' . uniqid('', true) . '@example.test');
        $customer->setFirstname('Integration');
        $customer->setLastname('Test');
        $customer->setGroupId($groupId);
        $customer->setWebsiteId((int) self::$objectManager->get(StoreManagerInterface::class)->getWebsite()->getId());
        $customerId = (int) self::$objectManager->get(CustomerRepositoryInterface::class)->save($customer)->getId();
        $this->customerIds[] = $customerId;

        return $customerId;
    }
}
