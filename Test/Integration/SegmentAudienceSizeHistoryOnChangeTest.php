<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\ObjectManagerInterface;
use Ordo\Automation\Model\CustomerTagManager;
use Ordo\Automation\Model\ResourceModel\Segment as SegmentResource;
use Ordo\Automation\Model\ResourceModel\Segment\Condition as SegmentConditionResource;
use Ordo\Automation\Model\Segment\SegmentAudienceSizeRecalculator;
use Ordo\Automation\Model\SegmentConditionFactory;
use Ordo\Automation\Model\SegmentFactory;
use PHPUnit\Framework\TestCase;

/**
 * Real-database coverage of SegmentAudienceSizeRecalculator's history writes: a pass that finds
 * the same size as last time must not add another ordo_segment_audience_size_history row, and a
 * pass that finds a different size must. Same conventions as SegmentAndRfmScenarioTest (real DI,
 * no rollback, tearDown() cleans up).
 *
 * Run from the Magento root: vendor/bin/phpunit --bootstrap app/bootstrap.php
 * vendor/michalper/ordo/Test/Integration/SegmentAudienceSizeHistoryOnChangeTest.php
 */
class SegmentAudienceSizeHistoryOnChangeTest extends TestCase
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
        $this->tag = 'ordo-history-test-' . uniqid();
    }

    protected function tearDown(): void
    {
        if ($this->customerId !== null) {
            self::$objectManager->get(CustomerTagManager::class)->removeTag($this->customerId, $this->tag);
            try {
                self::$objectManager->get(\Magento\Customer\Api\CustomerRepositoryInterface::class)
                    ->deleteById($this->customerId);
            } catch (\Throwable) {
                // Already gone - nothing left to clean up.
            }
            $this->customerId = null;
        }

        if ($this->segmentId !== null) {
            // History and condition rows cascade-delete via their FKs.
            $this->resourceConnection->getConnection()->delete(
                $this->resourceConnection->getTableName('ordo_segment'),
                ['entity_id = ?' => $this->segmentId]
            );
            $this->segmentId = null;
        }
    }

    public function testHistoryRowIsWrittenOnlyWhenTheAudienceSizeChanges(): void
    {
        $this->segmentId = $this->createTagSegment($this->tag);
        $recalculator = self::$objectManager->get(SegmentAudienceSizeRecalculator::class);

        // First pass: never computed before, so a row is written (size 0 - nobody has the tag yet).
        $recalculator->recalculateAll();
        self::assertSame([0], $this->historySizes());

        // Second pass, nothing changed: no new row. (Each pass first moves the last count out of
        // the cooldown window - otherwise the cron rightly skips a segment counted moments ago.)
        $this->expireCooldown();
        $recalculator->recalculateAll();
        self::assertSame([0], $this->historySizes());

        // A customer joins the segment: the next pass records the new size.
        $this->customerId = $this->createCustomer();
        self::$objectManager->get(CustomerTagManager::class)->addTag($this->customerId, $this->tag);
        $this->expireCooldown();
        $recalculator->recalculateAll();
        self::assertSame([0, 1], $this->historySizes());

        // The segment's own cached size is still refreshed on every pass.
        $cachedSize = $this->resourceConnection->getConnection()->fetchOne(
            $this->resourceConnection->getConnection()->select()
                ->from($this->resourceConnection->getTableName('ordo_segment'), ['estimated_audience_size'])
                ->where('entity_id = ?', $this->segmentId)
        );
        self::assertSame(1, (int) $cachedSize);
    }

    private function expireCooldown(): void
    {
        $this->resourceConnection->getConnection()->update(
            $this->resourceConnection->getTableName('ordo_segment'),
            ['audience_size_computed_at' => gmdate('Y-m-d H:i:s', time() - 3600)],
            ['entity_id = ?' => $this->segmentId]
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
