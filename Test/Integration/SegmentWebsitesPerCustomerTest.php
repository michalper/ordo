<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\ObjectManagerInterface;
use Magento\Quote\Model\QuoteFactory;
use Ordo\Automation\Model\Campaign\ConditionPool;
use Ordo\Automation\Model\SalesRule\Condition\CustomerSegment;
use Ordo\Automation\Model\Segment\SegmentMatcher;
use Ordo\Automation\Model\Segment\SegmentMemberResolver;
use Ordo\Automation\Model\Segment\SegmentMembership;
use PHPUnit\Framework\TestCase;

/**
 * A segment limited to a website, asked about one customer at a time, answers the same as its
 * members list: for the matcher, both campaign conditions, the service REST and GraphQL read, and
 * the cart price rule condition. Everything runs in one transaction that is rolled back.
 */
class SegmentWebsitesPerCustomerTest extends TestCase
{

    private const int WEBSITE = 1;
    /** Needs no real website: the segment does not refer to it by a foreign key. */
    private const int OTHER_WEBSITE = 65000;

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
    }

    protected function tearDown(): void
    {
        $this->connection->rollBack();
    }

    public function testOnlyCustomersOfTheSegmentsWebsitesAreInIt(): void
    {
        $groupId = $this->insert('customer_group', ['customer_group_code' => uniqid('ordo-'), 'tax_class_id' => 3]);
        $customer = $this->insert('customer_entity', [
            'email' => uniqid('segment-website-', true) . '@example.com',
            'group_id' => $groupId,
            'website_id' => self::WEBSITE,
        ]);
        $everywhere = $this->segment($groupId, []);
        $here = $this->segment($groupId, [self::OTHER_WEBSITE, self::WEBSITE]);
        $elsewhere = $this->segment($groupId, [self::OTHER_WEBSITE]);

        foreach ([[$everywhere, true], [$here, true], [$elsewhere, false]] as [$segmentId, $isMember]) {
            self::assertSame(
                $isMember ? [$customer] : [],
                self::$objectManager->get(SegmentMemberResolver::class)->getMatchingCustomerIds($segmentId)
            );
            self::assertSame(
                $isMember,
                self::$objectManager->get(SegmentMatcher::class)->isCustomerInSegment($segmentId, $customer)
            );
            self::assertSame($isMember, $this->condition('in_segment', $segmentId, $customer));
            self::assertSame(!$isMember, $this->condition('not_in_segment', $segmentId, $customer));
            self::assertSame($isMember, $this->cartRuleApplies($segmentId, $customer));
        }

        $segmentIds = self::$objectManager->get(SegmentMembership::class)->getSegmentIds($customer);
        self::assertContains($everywhere, $segmentIds);
        self::assertContains($here, $segmentIds);
        self::assertNotContains($elsewhere, $segmentIds);
    }

    private function condition(string $type, int $segmentId, int $customerId): bool
    {
        return self::$objectManager->get(ConditionPool::class)->get($type)
            ->isSatisfied(['customer_id' => $customerId], ['segment_id' => (string) $segmentId]);
    }

    private function cartRuleApplies(int $segmentId, int $customerId): bool
    {
        $quote = self::$objectManager->get(QuoteFactory::class)->create();
        $quote->setCustomerId($customerId);
        $condition = self::$objectManager->create(CustomerSegment::class);
        $condition->setOperator('==')->setValue($segmentId);

        return $condition->validate($quote);
    }

    /**
     * @param int[] $websiteIds
     */
    private function segment(int $groupId, array $websiteIds): int
    {
        $segmentId = $this->insert('ordo_segment', ['name' => uniqid('ordo-'), 'enabled' => 1]);
        $this->insert('ordo_segment_condition', [
            'segment_id' => $segmentId,
            'type' => 'customer_group_is',
            'params' => json_encode(['group_id' => (string) $groupId]),
        ]);
        foreach ($websiteIds as $websiteId) {
            $this->insert('ordo_segment_website', ['segment_id' => $segmentId, 'website_id' => $websiteId]);
        }

        return $segmentId;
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
