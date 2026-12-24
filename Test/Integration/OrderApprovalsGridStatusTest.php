<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\ObjectManagerInterface;
use Magento\Framework\View\Element\UiComponent\DataProvider\CollectionFactory;
use Ordo\Automation\Setup\Patch\Data\AddPendingApprovalOrderStatus;
use PHPUnit\Framework\TestCase;

/**
 * What the Order Approvals grid says about an order that somebody handled in the admin instead of
 * through the approval links. Everything lives in one transaction that is rolled back.
 *
 * Run from the Magento root: vendor/bin/phpunit --bootstrap app/bootstrap.php
 * vendor/michalper/ordo/Test/Integration/OrderApprovalsGridStatusTest.php
 */
class OrderApprovalsGridStatusTest extends TestCase
{
    private static ObjectManagerInterface $objectManager;

    private AdapterInterface $connection;

    private ResourceConnection $resource;

    public static function setUpBeforeClass(): void
    {
        require_once BP . '/app/bootstrap.php';
        self::$objectManager = Bootstrap::create(BP, $_SERVER)->getObjectManager();
        self::$objectManager->get(State::class)->setAreaCode('adminhtml');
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

    public function testStatusFollowsTheOrder(): void
    {
        $waiting = $this->approval('new', AddPendingApprovalOrderStatus::STATUS_PENDING_APPROVAL);
        $onHold = $this->approval('holded', 'holded', AddPendingApprovalOrderStatus::STATUS_PENDING_APPROVAL);
        $canceled = $this->approval('canceled', 'canceled');
        $movedThenHeld = $this->approval('holded', 'holded', 'processing');
        $approved = $this->approval('processing', 'processing', null, 'approved');
        $all = [$waiting, $onHold, $canceled, $movedThenHeld, $approved];

        self::assertSame([
            $approved => 'approved',
            $canceled => 'no_longer_waiting',
            $movedThenHeld => 'no_longer_waiting',
            $waiting => 'pending',
            $onHold => 'pending',
        ], $this->statuses($all));
        self::assertSame([$waiting, $onHold], array_keys($this->statuses($all, 'pending')));
        self::assertSame([$canceled, $movedThenHeld], array_keys($this->statuses($all, 'no_longer_waiting')));
    }

    private function approval(
        string $state,
        string $status,
        ?string $holdBeforeStatus = null,
        string $approvalStatus = 'pending'
    ): int {
        $this->connection->insert($this->resource->getTableName('sales_order'), [
            'state' => $state,
            'status' => $status,
            'hold_before_status' => $holdBeforeStatus,
        ]);
        $this->connection->insert($this->resource->getTableName('ordo_order_approval'), [
            'order_id' => (int) $this->connection->lastInsertId(),
            'admin_email' => 'boss@example.com',
            'token' => bin2hex(random_bytes(16)),
            'status' => $approvalStatus,
        ]);

        return (int) $this->connection->lastInsertId();
    }

    /**
     * @param int[] $ids
     * @return array<int, string> approval id => status, sorted the way the grid sorts them
     */
    private function statuses(array $ids, ?string $filter = null): array
    {
        $collection = self::$objectManager->get(CollectionFactory::class)
            ->getReport('ordo_orderapproval_listing_data_source');
        $collection->addFieldToFilter('entity_id', ['in' => $ids]);
        if ($filter !== null) {
            $collection->addFieldToFilter('status', ['eq' => $filter]);
        }
        $collection->addOrder('status', 'ASC');
        $collection->addOrder('entity_id', 'ASC');

        $statuses = [];
        foreach ($collection as $item) {
            $statuses[(int) $item->getData('entity_id')] = (string) $item->getData('status');
        }
        self::assertCount($collection->getSize(), $statuses);

        return $statuses;
    }
}
