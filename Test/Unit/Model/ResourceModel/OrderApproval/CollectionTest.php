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
    public function testAddStalePendingFilterIsFluent(): void
    {
        [$entityFactory, $logger, $fetchStrategy, $eventManager] = $this->makeCollectionDeps();
        $collection = new Collection($entityFactory, $logger, $fetchStrategy, $eventManager, null, $this->makeResource());

        self::assertSame($collection, $collection->addStalePendingFilter('2026-01-01 00:00:00'));
    }

    /**
     * Narrows to approvals whose order belongs to the given store view, via a subquery on the
     * order table (a join would make the stale filter's status/created_at ambiguous).
     */
    public function testAddOrderStoreFilterRestrictsToOrdersOfThatStore(): void
    {
        $whereCalls = [];
        $fromCalls = [];
        $select = $this->createStub(Select::class);
        $select->method('from')->willReturnCallback(
            function (mixed $table, mixed $cols = '*') use ($select, &$fromCalls): Select {
                $fromCalls[] = [$table, $cols];
                return $select;
            }
        );
        $select->method('where')->willReturnCallback(
            function (string $cond, mixed $value = null) use ($select, &$whereCalls): Select {
                $whereCalls[] = [$cond, $value];
                return $select;
            }
        );

        $select->method('assemble')->willReturn('SELECT orders_of_store');

        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($select);

        $resource = $this->createStub(AbstractDb::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getMainTable')->willReturn('ordo_order_approval');
        $resource->method('getIdFieldName')->willReturn('entity_id');
        $resource->method('getTable')->willReturnArgument(0);

        [$entityFactory, $logger, $fetchStrategy, $eventManager] = $this->makeCollectionDeps();
        $collection = new Collection($entityFactory, $logger, $fetchStrategy, $eventManager, null, $resource);

        $fromCalls = [];
        self::assertSame($collection, $collection->addOrderStoreFilter(3));
        self::assertSame([['sales_order', ['entity_id']]], $fromCalls);
        self::assertSame([['store_id = ?', 3], ['main_table.order_id IN (SELECT orders_of_store)', null]], $whereCalls);
    }
}
