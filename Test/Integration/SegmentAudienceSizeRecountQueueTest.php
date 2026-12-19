<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\ObjectManagerInterface;
use Ordo\Automation\Model\CustomerTagManager;
use Ordo\Automation\Model\Queue\SegmentAudienceSizeConsumer;
use Ordo\Automation\Model\Queue\SegmentAudienceSizePublisher;
use Ordo\Automation\Model\ResourceModel\Segment as SegmentResource;
use Ordo\Automation\Model\ResourceModel\Segment\Condition as SegmentConditionResource;
use Ordo\Automation\Model\Segment\SegmentAudienceSizeRecalculator;
use Ordo\Automation\Model\SegmentConditionFactory;
use Ordo\Automation\Model\SegmentFactory;
use PHPUnit\Framework\TestCase;

/**
 * Real-database coverage of the queued audience size recount: requests are deduplicated by the
 * segment row's own status (one queue message no matter how many requests), the cooldown skips a
 * segment counted moments ago, a stuck queued/running status recovers after the stale timeout,
 * the consumer stores the count and releases the segment, and the hourly cron never counts a
 * segment that is queued for the consumer. The consumer is invoked directly with the message body
 * (the queue round trip itself is the same Magento wiring SegmentBulkActionQueueWiringTest covers).
 *
 * Same conventions as SegmentAudienceSizeHistoryOnChangeTest (real DI, no rollback, tearDown()
 * cleans up). Stop the supervisord consumers first (AGENTS.md), or a background consumer may
 * process this test's message before it does.
 */
class SegmentAudienceSizeRecountQueueTest extends TestCase
{
    private static ObjectManagerInterface $objectManager;

    private ResourceConnection $resourceConnection;
    private ?int $segmentId = null;
    private ?int $customerId = null;
    private string $tag = '';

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
        $this->resourceConnection = self::$objectManager->get(ResourceConnection::class);
        $this->tag = 'ordo-recount-test-' . uniqid();
        $this->segmentId = $this->createTagSegment($this->tag);
    }

    protected function tearDown(): void
    {
        $connection = $this->resourceConnection->getConnection();
        $connection->delete($this->resourceConnection->getTableName('queue_message'), [
            'topic_name = ?' => SegmentAudienceSizePublisher::TOPIC,
            // The DB queue stores the string message JSON-encoded.
            'body = ?' => json_encode((string) $this->segmentId),
        ]);

        if ($this->customerId !== null) {
            self::$objectManager->get(CustomerTagManager::class)->removeTag($this->customerId, $this->tag);
            try {
                self::$objectManager->get(\Magento\Customer\Api\CustomerRepositoryInterface::class)
                    ->deleteById($this->customerId);
            } catch (\Throwable) {
                // Already gone.
            }
            $this->customerId = null;
        }

        $connection->delete($this->resourceConnection->getTableName('ordo_segment'), ['entity_id = ?' => $this->segmentId]);
        $this->segmentId = null;
    }

    public function testRepeatedRequestsQueueOneMessageAndTheConsumerStoresTheCount(): void
    {
        $this->customerId = $this->createCustomer();
        self::$objectManager->get(CustomerTagManager::class)->addTag($this->customerId, $this->tag);
        $publisher = self::$objectManager->get(SegmentAudienceSizePublisher::class);

        $queued = 0;
        for ($i = 0; $i < 10; $i++) {
            $queued += $publisher->request((int) $this->segmentId) ? 1 : 0;
        }

        self::assertSame(1, $queued);
        self::assertSame(1, $this->queuedMessageCount());
        self::assertSame('queued', $this->row()['audience_size_status']);

        self::$objectManager->get(SegmentAudienceSizeConsumer::class)->execute((string) $this->segmentId);

        $row = $this->row();
        self::assertSame('1', (string) $row['estimated_audience_size']);
        self::assertNotNull($row['audience_size_computed_at']);
        self::assertSame('idle', $row['audience_size_status']);
        self::assertNull($row['audience_size_requested_at']);
        self::assertSame([1], $this->historySizes());

        // A second delivery of the same message finds the segment idle and does not count again.
        $computedAt = $row['audience_size_computed_at'];
        $this->setColumns(['audience_size_computed_at' => '2020-01-01 00:00:00']);
        self::$objectManager->get(SegmentAudienceSizeConsumer::class)->execute((string) $this->segmentId);
        self::assertSame('2020-01-01 00:00:00', $this->row()['audience_size_computed_at']);
        self::assertNotSame('2020-01-01 00:00:00', $computedAt);
    }

    public function testCooldownSkipsASegmentCountedMomentsAgo(): void
    {
        $publisher = self::$objectManager->get(SegmentAudienceSizePublisher::class);

        $this->setColumns([
            'audience_size_computed_at' => gmdate('Y-m-d H:i:s', time() - 60),
            'members_computed_at' => gmdate('Y-m-d H:i:s', time() - 60),
        ]);
        self::assertFalse($publisher->request((int) $this->segmentId));
        self::assertSame('idle', $this->row()['audience_size_status']);

        $this->setColumns(['audience_size_computed_at' => gmdate('Y-m-d H:i:s', time() - 360)]);
        self::assertTrue($publisher->request((int) $this->segmentId));
    }

    public function testASegmentWithoutStoredMembersIsRecountedEvenInsideTheCooldown(): void
    {
        $this->setColumns([
            'audience_size_computed_at' => gmdate('Y-m-d H:i:s', time() - 60),
            'members_computed_at' => null,
        ]);

        self::assertTrue(self::$objectManager->get(SegmentAudienceSizePublisher::class)->request((int) $this->segmentId));
    }

    public function testAStuckQueuedOrRunningStatusRecoversAfterTheStaleTimeout(): void
    {
        $publisher = self::$objectManager->get(SegmentAudienceSizePublisher::class);

        $this->setColumns([
            'audience_size_status' => 'running',
            'audience_size_requested_at' => gmdate('Y-m-d H:i:s', time() - 60),
        ]);
        self::assertFalse($publisher->request((int) $this->segmentId), 'a live recount is not queued again');

        $this->setColumns([
            'audience_size_status' => 'running',
            'audience_size_requested_at' => gmdate('Y-m-d H:i:s', time() - 1860),
        ]);
        self::assertTrue($publisher->request((int) $this->segmentId), 'a crashed recount does not lock the segment');
        self::assertSame('queued', $this->row()['audience_size_status']);
    }

    public function testTheHourlyCronSkipsASegmentQueuedForTheConsumer(): void
    {
        self::assertTrue(self::$objectManager->get(SegmentAudienceSizePublisher::class)->request((int) $this->segmentId));

        self::$objectManager->get(SegmentAudienceSizeRecalculator::class)->recalculateAll();

        $row = $this->row();
        self::assertSame('queued', $row['audience_size_status'], 'left for the consumer');
        self::assertNull($row['audience_size_computed_at'], 'not counted by the cron');
    }

    public function testTheHourlyCronCountsAnIdleSegmentAndReleasesIt(): void
    {
        self::$objectManager->get(SegmentAudienceSizeRecalculator::class)->recalculateAll();

        $row = $this->row();
        self::assertSame('0', (string) $row['estimated_audience_size']);
        self::assertNotNull($row['audience_size_computed_at']);
        self::assertSame('idle', $row['audience_size_status']);
    }

    /**
     * @return array<string, mixed>
     */
    private function row(): array
    {
        $connection = $this->resourceConnection->getConnection();

        return $connection->fetchRow(
            $connection->select()
                ->from($this->resourceConnection->getTableName('ordo_segment'))
                ->where('entity_id = ?', $this->segmentId)
        );
    }

    /**
     * @param array<string, mixed> $columns
     */
    private function setColumns(array $columns): void
    {
        $this->resourceConnection->getConnection()->update(
            $this->resourceConnection->getTableName('ordo_segment'),
            $columns,
            ['entity_id = ?' => $this->segmentId]
        );
    }

    private function queuedMessageCount(): int
    {
        $connection = $this->resourceConnection->getConnection();

        return (int) $connection->fetchOne(
            $connection->select()
                ->from($this->resourceConnection->getTableName('queue_message'), ['COUNT(*)'])
                ->where('topic_name = ?', SegmentAudienceSizePublisher::TOPIC)
                ->where('body = ?', json_encode((string) $this->segmentId))
        );
    }

    /**
     * @return int[]
     */
    private function historySizes(): array
    {
        $connection = $this->resourceConnection->getConnection();

        return array_map('intval', $connection->fetchCol(
            $connection->select()
                ->from($this->resourceConnection->getTableName('ordo_segment_audience_size_history'), ['audience_size'])
                ->where('segment_id = ?', $this->segmentId)
                ->order('entity_id ASC')
        ));
    }

    private function createTagSegment(string $tag): int
    {
        $segment = self::$objectManager->get(SegmentFactory::class)->create();
        $segment->setName('Integration test segment ' . uniqid('', true));
        $segment->setEnabled(true);
        self::$objectManager->get(SegmentResource::class)->save($segment);
        $segmentId = (int) $segment->getEntityId();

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
        $customerFactory = self::$objectManager->get(\Magento\Customer\Api\Data\CustomerInterfaceFactory::class);
        $customer = $customerFactory->create();
        $customer->setEmail('ordo-automation-test-' . uniqid('', true) . '@example.test');
        $customer->setFirstname('Integration');
        $customer->setLastname('Test');
        $customer->setWebsiteId(
            (int) self::$objectManager->get(\Magento\Store\Model\StoreManagerInterface::class)->getWebsite()->getId()
        );

        return (int) self::$objectManager->get(\Magento\Customer\Api\CustomerRepositoryInterface::class)
            ->save($customer)->getId();
    }
}
