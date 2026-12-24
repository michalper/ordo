<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\ObjectManagerInterface;
use Magento\SalesRule\Model\Rule\Condition\Combine;
use Ordo\Automation\Model\ResourceModel\Segment as SegmentResource;
use Ordo\Automation\Model\SalesRule\Condition\CustomerSegment;
use Ordo\Automation\Model\Segment;
use Ordo\Automation\Model\Segment\SegmentDeleter;
use Ordo\Automation\Model\SegmentFactory;
use PHPUnit\Framework\TestCase;

/**
 * Deleting a segment against the real tables, with every kind of place that can use one. Runs in a
 * transaction that is rolled back.
 */
class SegmentInUseTest extends TestCase
{
    private static ObjectManagerInterface $objectManager;

    private AdapterInterface $connection;

    public static function setUpBeforeClass(): void
    {
        require_once BP . '/app/bootstrap.php';
        self::$objectManager = Bootstrap::create(BP, $_SERVER)->getObjectManager();
    }

    protected function setUp(): void
    {
        $this->connection = self::$objectManager->get(ResourceConnection::class)->getConnection();
        $this->connection->beginTransaction();
    }

    protected function tearDown(): void
    {
        $this->connection->rollBack();
    }

    public function testAUsedSegmentStaysAndTheMessageListsEveryPlace(): void
    {
        $segment = $this->segment('Used');
        $id = (int) $segment->getId();
        $params = json_encode(['segment_id' => (string) $id]);

        $this->insert('ordo_campaign_trigger', [
            'campaign_id' => $this->insert('ordo_campaign', ['name' => 'By trigger']),
            'trigger_event' => 'segment_joined',
            'params' => $params,
        ]);
        $this->insert('ordo_campaign_condition', [
            'campaign_id' => $this->insert('ordo_campaign', ['name' => 'By group']),
            'type' => 'group',
            'params' => json_encode(['logic' => 'any', 'conditions' => [
                ['type' => 'in_segment', 'params' => ['segment_id' => (string) $id]],
            ]]),
        ]);
        $this->insert('ordo_segment_condition', [
            'segment_id' => (int) $this->segment('Outer')->getId(),
            'type' => 'not_in_segment',
            'params' => $params,
        ]);
        $this->insert('ordo_ad_audience', ['name' => 'Ads', 'segment_id' => $id, 'platform' => 'meta']);
        $this->insert('salesrule', [
            'name' => 'Discount',
            'conditions_serialized' => json_encode(['type' => Combine::class, 'conditions' => [[
                'type' => CustomerSegment::class,
                'attribute' => CustomerSegment::ATTRIBUTE,
                'operator' => '==',
                'value' => (string) $id,
            ]]]),
        ]);

        try {
            self::$objectManager->get(SegmentDeleter::class)->delete($segment);
            self::fail('A used segment was deleted.');
        } catch (LocalizedException $e) {
            self::assertSame(
                '"Used" is still used by: campaign "By trigger", campaign "By group", segment "Outer",'
                . ' ad audience "Ads", cart price rule "Discount". Remove it there first.',
                $e->getMessage()
            );
        }
        self::assertTrue($this->exists($id));
    }

    public function testAnUnusedSegmentIsDeleted(): void
    {
        $segment = $this->segment('Unused');
        $id = (int) $segment->getId();

        self::$objectManager->get(SegmentDeleter::class)->delete($segment);

        self::assertFalse($this->exists($id));
    }

    private function segment(string $name): Segment
    {
        $segment = self::$objectManager->get(SegmentFactory::class)->create();
        $segment->setName($name);
        self::$objectManager->get(SegmentResource::class)->save($segment);

        return $segment;
    }

    private function exists(int $segmentId): bool
    {
        return (bool) $this->connection->fetchOne(
            $this->connection->select()
                ->from($this->connection->getTableName('ordo_segment'), ['entity_id'])
                ->where('entity_id = ?', $segmentId)
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    private function insert(string $table, array $row): int
    {
        $this->connection->insert($this->connection->getTableName($table), $row);

        return (int) $this->connection->lastInsertId();
    }
}
