<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\CustomerInterfaceFactory;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\ObjectManagerInterface;
use Magento\Framework\Registry;
use Magento\Store\Model\StoreManagerInterface;
use Ordo\Automation\Model\CustomerTagManager;
use Ordo\Automation\Model\ResourceModel\Segment as SegmentResource;
use Ordo\Automation\Model\ResourceModel\Segment\Condition as SegmentConditionResource;
use Ordo\Automation\Model\Segment\SegmentAudienceSizeRecalculator;
use Ordo\Automation\Model\Segment\SegmentMemberResolver;
use Ordo\Automation\Model\Segment\SegmentMemberStore;
use Ordo\Automation\Model\SegmentConditionFactory;
use Ordo\Automation\Model\SegmentFactory;
use PHPUnit\Framework\TestCase;

/**
 * The stored segment membership (ordo_segment_member, docs/adr/0117) against the live resolver,
 * on a real database: a recount stores exactly what SegmentMemberResolver returns, a later recount
 * after members joined/left applies only the difference, deleting a customer or a segment removes
 * their rows, and the readers (overlap counts, RFM names) see the stored rows.
 *
 * testEveryRecountedSegmentMatchesTheResolver() also runs over every segment already in the
 * database - on the sandbox with Test/Perf/perf-seed.sh data in place, that is the seeded
 * segments over 50k customers.
 *
 * Same conventions as SegmentAudienceSizeRecountQueueTest (real DI, no rollback, tearDown()
 * cleans up). Stop the supervisord consumers first (AGENTS.md).
 */
class SegmentStoredMembershipTest extends TestCase
{
    private static ObjectManagerInterface $objectManager;

    private ResourceConnection $resourceConnection;

    /** @var int[] */
    private array $customerIds = [];

    /** @var int[] */
    private array $segmentIds = [];

    private string $tagA = '';
    private string $tagB = '';

    public static function setUpBeforeClass(): void
    {
        require_once BP . '/app/bootstrap.php';
        self::$objectManager = Bootstrap::create(BP, $_SERVER)->getObjectManager();
        self::$objectManager->get(State::class)->setAreaCode('adminhtml');
        self::$objectManager->get(Registry::class)->register('isSecureArea', true);
    }

    protected function setUp(): void
    {
        $this->resourceConnection = self::$objectManager->get(ResourceConnection::class);
        $this->tagA = 'ordo-stored-a-' . uniqid();
        $this->tagB = 'ordo-stored-b-' . uniqid();
    }

    protected function tearDown(): void
    {
        $tagManager = self::$objectManager->get(CustomerTagManager::class);
        foreach ($this->customerIds as $customerId) {
            $tagManager->removeTag($customerId, $this->tagA);
            $tagManager->removeTag($customerId, $this->tagB);
            try {
                self::$objectManager->get(CustomerRepositoryInterface::class)->deleteById($customerId);
            } catch (\Throwable) {
                // Already deleted by the test.
            }
        }
        foreach ($this->segmentIds as $segmentId) {
            $this->resourceConnection->getConnection()->delete(
                $this->resourceConnection->getTableName('ordo_segment'),
                ['entity_id = ?' => $segmentId]
            );
        }
        $this->customerIds = [];
        $this->segmentIds = [];
    }

    public function testARecountStoresExactlyTheResolvedMembersAndLaterOnlyTheDifference(): void
    {
        $tagManager = self::$objectManager->get(CustomerTagManager::class);
        [$c1, $c2, $c3, $c4] = [$this->createCustomer(), $this->createCustomer(), $this->createCustomer(), $this->createCustomer()];
        foreach ([$c1, $c2, $c3] as $customerId) {
            $tagManager->addTag($customerId, $this->tagA);
        }
        $segmentId = $this->createTagSegment($this->tagA);
        $store = self::$objectManager->get(SegmentMemberStore::class);

        self::assertNull($store->getComputedAt($segmentId), 'nothing stored before the first recount');
        $this->recount($segmentId);

        self::assertSame([$c1, $c2, $c3], $store->fetchCustomerIds($segmentId));
        self::assertSame($this->resolve($segmentId), $store->fetchCustomerIds($segmentId));
        self::assertNotNull($store->getComputedAt($segmentId));

        // c2 leaves, c4 joins: the next recount deletes c2's row, inserts c4's, leaves c1/c3 alone.
        $tagManager->removeTag($c2, $this->tagA);
        $tagManager->addTag($c4, $this->tagA);
        $this->recount($segmentId);

        self::assertSame([$c1, $c3, $c4], $store->fetchCustomerIds($segmentId));
        self::assertSame($this->resolve($segmentId), $store->fetchCustomerIds($segmentId));
        self::assertSame([$c3], $store->fetchCustomerIdsPage($segmentId, 1, 2));
        self::assertSame(3, $store->countMembers($segmentId));

        // Deleting a customer removes their membership (foreign key cascade).
        self::$objectManager->get(CustomerRepositoryInterface::class)->deleteById($c1);
        self::assertSame([$c3, $c4], $store->fetchCustomerIds($segmentId));
    }

    public function testOverlapAndRfmNamesAreReadFromTheStoredMembership(): void
    {
        $tagManager = self::$objectManager->get(CustomerTagManager::class);
        [$both, $onlyA, $onlyB] = [$this->createCustomer(), $this->createCustomer(), $this->createCustomer()];
        $tagManager->addTag($both, $this->tagA);
        $tagManager->addTag($both, $this->tagB);
        $tagManager->addTag($onlyA, $this->tagA);
        $tagManager->addTag($onlyB, $this->tagB);
        $segmentA = $this->createTagSegment($this->tagA, 'Stored A');
        $segmentB = $this->createTagSegment($this->tagB, 'Stored B');
        $this->recount($segmentA);
        $this->recount($segmentB);
        $store = self::$objectManager->get(SegmentMemberStore::class);

        self::assertSame(2, $store->countMembers($segmentA));
        self::assertSame(2, $store->countMembers($segmentB));
        self::assertSame(1, $store->countSharedMembers($segmentA, $segmentB));
        self::assertSame(
            count(array_intersect($this->resolve($segmentA), $this->resolve($segmentB))),
            $store->countSharedMembers($segmentA, $segmentB)
        );

        $names = $store->fetchEnabledSegmentNamesByCustomer([$both, $onlyA, $onlyB]);
        self::assertSame([$segmentA => 'Stored A', $segmentB => 'Stored B'], $this->namesOf($names[$both], $segmentA, $segmentB));
        self::assertStringStartsWith('Stored A', $names[$onlyA][0]);
        self::assertStringStartsWith('Stored B', $names[$onlyB][0]);

        // A segment saved since its last recount (members_computed_at cleared) is left out.
        $this->resourceConnection->getConnection()->update(
            $this->resourceConnection->getTableName('ordo_segment'),
            ['members_computed_at' => null],
            ['entity_id = ?' => $segmentB]
        );
        self::assertArrayNotHasKey($onlyB, $store->fetchEnabledSegmentNamesByCustomer([$onlyB]));

        // Deleting a segment removes its rows (foreign key cascade).
        $this->resourceConnection->getConnection()->delete(
            $this->resourceConnection->getTableName('ordo_segment'),
            ['entity_id = ?' => $segmentA]
        );
        self::assertSame([], $store->fetchCustomerIds($segmentA));
    }

    public function testEveryRecountedSegmentMatchesTheResolver(): void
    {
        $tagManager = self::$objectManager->get(CustomerTagManager::class);
        $customerId = $this->createCustomer();
        $tagManager->addTag($customerId, $this->tagA);
        $this->createTagSegment($this->tagA);

        $connection = $this->resourceConnection->getConnection();
        $segmentTable = $this->resourceConnection->getTableName('ordo_segment');
        // Out of the cooldown, so the pass below recounts every idle segment.
        $connection->update($segmentTable, ['audience_size_computed_at' => null], ['audience_size_status = ?' => 'idle']);

        $passStartedAt = gmdate('Y-m-d H:i:s');
        self::assertGreaterThan(0, self::$objectManager->get(SegmentAudienceSizeRecalculator::class)->recalculateAll());

        $recounted = array_map('intval', $connection->fetchCol(
            $connection->select()->from($segmentTable, ['entity_id'])->where('members_computed_at >= ?', $passStartedAt)
        ));
        self::assertNotEmpty($recounted);
        $store = self::$objectManager->get(SegmentMemberStore::class);
        foreach ($recounted as $segmentId) {
            self::assertSame(
                $this->resolve($segmentId),
                $store->fetchCustomerIds($segmentId),
                'stored membership of segment #' . $segmentId
            );
        }
    }

    private function recount(int $segmentId): void
    {
        // Out of the cooldown, as an hour after the previous recount.
        $this->resourceConnection->getConnection()->update(
            $this->resourceConnection->getTableName('ordo_segment'),
            ['audience_size_computed_at' => null, 'members_computed_at' => null],
            ['entity_id = ?' => $segmentId]
        );
        self::assertTrue(
            self::$objectManager->get(SegmentAudienceSizeRecalculator::class)->refreshMembershipIfOlderThan($segmentId, 0)
        );
    }

    /**
     * @return int[] the resolver's members, sorted like the store returns them
     */
    private function resolve(int $segmentId): array
    {
        $ids = array_map('intval', self::$objectManager->get(SegmentMemberResolver::class)->getMatchingCustomerIds($segmentId));
        sort($ids);

        return array_values(array_unique($ids));
    }

    /**
     * @param string[] $names
     * @return array<int, string>
     */
    private function namesOf(array $names, int $segmentA, int $segmentB): array
    {
        return [$segmentA => $names[0], $segmentB => $names[1]];
    }

    private function createTagSegment(string $tag, string $name = 'Stored membership test'): int
    {
        $segment = self::$objectManager->get(SegmentFactory::class)->create();
        $segment->setName($name);
        $segment->setEnabled(true);
        self::$objectManager->get(SegmentResource::class)->save($segment);
        $segmentId = (int) $segment->getEntityId();
        $this->segmentIds[] = $segmentId;

        $condition = self::$objectManager->get(SegmentConditionFactory::class)->create();
        $condition->setData([
            'segment_id' => $segmentId,
            'type' => 'tag',
            'params' => json_encode(['tags' => [$tag]]),
            'sort_order' => 0,
        ]);
        self::$objectManager->get(SegmentConditionResource::class)->save($condition);

        return $segmentId;
    }

    private function createCustomer(): int
    {
        $customer = self::$objectManager->get(CustomerInterfaceFactory::class)->create();
        $customer->setEmail('ordo-stored-membership-' . uniqid('', true) . '@example.test');
        $customer->setFirstname('Stored');
        $customer->setLastname('Membership');
        $customer->setWebsiteId((int) self::$objectManager->get(StoreManagerInterface::class)->getWebsite()->getId());
        $customerId = (int) self::$objectManager->get(CustomerRepositoryInterface::class)->save($customer)->getId();
        $this->customerIds[] = $customerId;

        return $customerId;
    }
}
