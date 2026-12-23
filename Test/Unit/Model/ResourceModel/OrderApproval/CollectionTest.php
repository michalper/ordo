<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\ResourceModel\OrderApproval;

use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Model\ResourceModel\Db\AbstractDb;
use Ordo\Automation\Model\ResourceModel\OrderApproval\Collection;
use Ordo\Automation\Test\Unit\Model\ResourceModel\AbstractCollectionTestCase;

class CollectionTest extends AbstractCollectionTestCase
{
    /**
     * An order that is no longer held for approval has nothing left to approve, so its approval must
     * not be chased even though the approval row itself still says pending.
     */
    public function testAddStalePendingFilterSkipsOrdersThatNoLongerWait(): void
    {
        $whereCalls = [];
        $fromCalls = [];
        $collection = $this->makeRecordingCollection($whereCalls, $fromCalls);

        self::assertSame($collection, $collection->addStalePendingFilter('2026-01-01 00:00:00'));
        self::assertSame([['sales_order', ['entity_id']]], $fromCalls);
        self::assertSame([
            [['status', 'pending'], null],
            [['created_at', ['lteq' => '2026-01-01 00:00:00']], null],
            ['status = ?', 'ordo_pending_approval'],
            ['main_table.order_id IN (SELECT orders)', null],
        ], $whereCalls);
    }

    /**
     * Narrows to approvals whose order belongs to the given store view, via a subquery on the
     * order table (a join would make the stale filter's status/created_at ambiguous).
     */
    public function testAddOrderStoreFilterRestrictsToOrdersOfThatStore(): void
    {
        $whereCalls = [];
        $fromCalls = [];
        $collection = $this->makeRecordingCollection($whereCalls, $fromCalls);

        self::assertSame($collection, $collection->addOrderStoreFilter(3));
        self::assertSame([['sales_order', ['entity_id']]], $fromCalls);
        self::assertSame([['store_id = ?', 3], ['main_table.order_id IN (SELECT orders)', null]], $whereCalls);
    }

    /**
     * @param array<int, array{0: mixed, 1: mixed}> $whereCalls
     * @param array<int, array{0: mixed, 1: mixed}> $fromCalls
     */
    private function makeRecordingCollection(array &$whereCalls, array &$fromCalls): Collection
    {
        $select = $this->createStub(Select::class);
        $select->method('from')->willReturnCallback(
            function (mixed $table, mixed $cols = '*') use ($select, &$fromCalls): Select {
                $fromCalls[] = [$table, $cols];
                return $select;
            }
        );
        $select->method('where')->willReturnCallback(
            function (mixed $cond, mixed $value = null) use ($select, &$whereCalls): Select {
                $decoded = json_decode((string) $cond, true);
                $whereCalls[] = [$decoded ?? $cond, $value];
                return $select;
            }
        );
        $select->method('assemble')->willReturn('SELECT orders');

        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->method('quoteIdentifier')->willReturnArgument(0);
        $connection->method('prepareSqlCondition')->willReturnCallback(
            static fn (mixed $field, mixed $condition): string => (string) json_encode([$field, $condition])
        );

        $resource = $this->createStub(AbstractDb::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getMainTable')->willReturn('ordo_order_approval');
        $resource->method('getIdFieldName')->willReturn('entity_id');
        $resource->method('getTable')->willReturnArgument(0);

        [$entityFactory, $logger, $fetchStrategy, $eventManager] = $this->makeCollectionDeps();
        $collection = new Collection($entityFactory, $logger, $fetchStrategy, $eventManager, null, $resource);
        $fromCalls = [];

        return $collection;
    }
}
