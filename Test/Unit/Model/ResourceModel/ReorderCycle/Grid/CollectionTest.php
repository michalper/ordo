<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\ResourceModel\ReorderCycle\Grid;

use Magento\Framework\App\ObjectManager;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Data\Collection\Db\FetchStrategyInterface;
use Magento\Framework\Data\Collection\EntityFactoryInterface;
use Magento\Framework\DataObject;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Model\ResourceModel\Db\AbstractDb;
use Magento\Framework\ObjectManagerInterface;
use Ordo\Automation\Model\ResourceModel\ReorderCycle\Grid\Collection;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Same ObjectManager-singleton-stubbing technique Campaign\Grid\CollectionTest already
 * establishes for a SearchResult-based grid collection - see that test's own docblock for why.
 */
class CollectionTest extends TestCase
{
    protected function tearDown(): void
    {
        ObjectManager::setInstance($this->createStub(ObjectManagerInterface::class));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testInitSelectJoinsOnlyTheCustomer(): void
    {
        $select = $this->createMock(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('group')->willReturnSelf();
        $select->method('assemble')->willReturn('SELECT 1');

        $joins = [];
        $select->method('joinLeft')->willReturnCallback(function ($name, $cond, $cols) use (&$joins, $select) {
            $joins[] = ['name' => $name, 'cond' => $cond, 'cols' => $cols];
            return $select;
        });

        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($select);

        $resource = $this->createStub(AbstractDb::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getMainTable')->willReturn('ordo_reorder_cycle');
        $resource->method('getIdFieldName')->willReturn('entity_id');
        $resource->method('getTable')->willReturnCallback(fn (string $table) => $table);

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(
            fn ($table) => is_string($table) ? $table : 'ordo_reorder_cycle'
        );

        $objectManager = $this->createMock(ObjectManagerInterface::class);
        $objectManager->method('create')->willReturn($resource);
        $objectManager->method('get')->willReturnMap([[ResourceConnection::class, $resourceConnection]]);
        ObjectManager::setInstance($objectManager);

        new Collection(
            $this->createStub(EntityFactoryInterface::class),
            $this->createStub(LoggerInterface::class),
            $this->createStub(FetchStrategyInterface::class),
            $this->createStub(ManagerInterface::class),
            $resourceConnection
        );

        self::assertCount(1, $joins, 'only the customer join - product name and reminders are per page');

        self::assertSame(['customer' => 'customer_entity'], $joins[0]['name']);
        self::assertSame('customer.entity_id = main_table.customer_id', $joins[0]['cond']);
        self::assertSame(
            "CONCAT(customer.firstname, ' ', customer.lastname)",
            (string) $joins[0]['cols']['customer_name']
        );
        self::assertSame('customer.email', $joins[0]['cols']['customer_email']);
    }

    /**
     * Same ObjectManager stubbing as the test above, for tests that need a fully built collection.
     */
    private function buildCollection(AdapterInterface $connection): Collection
    {
        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(
            static fn ($table) => is_string($table) ? $table : 'ordo_reorder_cycle'
        );

        $resourceModel = $this->createStub(AbstractDb::class);
        $resourceModel->method('getConnection')->willReturn($connection);
        $resourceModel->method('getIdFieldName')->willReturn('entity_id');

        $objectManager = $this->createStub(ObjectManagerInterface::class);
        $objectManager->method('get')->willReturn($resourceConnection);
        $objectManager->method('create')->willReturn($resourceModel);
        ObjectManager::setInstance($objectManager);

        $collection = new Collection(
            $this->createStub(EntityFactoryInterface::class),
            $this->createStub(LoggerInterface::class),
            $this->createStub(FetchStrategyInterface::class),
            $this->createStub(ManagerInterface::class),
            $resourceConnection
        );
        $collection->getSelect();

        return $collection;
    }

    private function runAfterLoad(Collection $collection): void
    {
        $method = new \ReflectionMethod($collection, '_afterLoad');
        self::assertSame($collection, $method->invoke($collection));
    }

    public function testAfterLoadFillsProductNameAndReminderOutcomeForThePageOnly(): void
    {
        $calls = [];
        $select = $this->createStub(Select::class);
        foreach (['from', 'where', 'group', 'join'] as $method) {
            $select->method($method)->willReturnCallback(
                function (...$args) use (&$calls, $select, $method): Select {
                    $calls[] = [$method, $args];

                    return $select;
                }
            );
        }
        $select->method('joinLeft')->willReturnSelf();

        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->expects(self::once())->method('fetchPairs')->with($select)
            ->willReturn(['SKU-A' => 'Coffee beans']);
        $connection->expects(self::once())->method('fetchAssoc')->with($select)->willReturn([
            11 => ['reorder_cycle_id' => '11', 'reminders_sent' => '3', 'last_reminder_sent_at' => '2026-12-01 10:00:00', 'reordered' => '1'],
            12 => ['reorder_cycle_id' => '12', 'reminders_sent' => '1', 'last_reminder_sent_at' => '2026-11-01 10:00:00', 'reordered' => '0'],
        ]);

        $collection = $this->buildCollection($connection);
        $calls = [];
        $items = [
            new DataObject(['id' => 11, 'entity_id' => '11', 'sku' => 'SKU-A']),
            new DataObject(['id' => 12, 'entity_id' => '12', 'sku' => 'SKU-A']),
            new DataObject(['id' => 13, 'entity_id' => '13', 'sku' => 'SKU-B']),
        ];
        foreach ($items as $item) {
            $collection->addItem($item);
        }

        $this->runAfterLoad($collection);

        $rows = array_map(
            static fn (DataObject $item): array => [
                $item->getData('product_name'),
                $item->getData('reminders_sent'),
                $item->getData('last_reminder_sent_at'),
                $item->getData('reordered'),
            ],
            $items
        );
        self::assertSame([
            ['Coffee beans', '3', '2026-12-01 10:00:00', 'Yes'],
            ['Coffee beans', '1', '2026-11-01 10:00:00', 'No'],
            [null, '0', null, 'No'],
        ], $rows);

        self::assertSame('sales_order_item', $calls[0][1][0]);
        self::assertSame('MAX(item_id)', (string) $calls[0][1][1]['item_id']);
        self::assertSame(['where', ['sku IN (?)', ['SKU-A', 'SKU-B'], null]], $calls[1]);
        self::assertSame(['group', ['sku']], $calls[2]);
        self::assertSame([['item' => 'sales_order_item'], ['sku', 'name']], array_slice($calls[3][1], 0, 2));
        self::assertSame('join', $calls[4][0]);
        self::assertSame(
            [['newest' => $select], 'newest.item_id = item.item_id', []],
            array_slice($calls[4][1], 0, 3)
        );

        self::assertSame('ordo_reorder_reminder_log', $calls[5][1][0]);
        $columns = $calls[5][1][1];
        self::assertSame('reorder_cycle_id', $columns[0]);
        self::assertSame('COUNT(*)', (string) $columns['reminders_sent']);
        self::assertSame('MAX(sent_at)', (string) $columns['last_reminder_sent_at']);
        self::assertSame('MAX(reacted)', (string) $columns['reordered']);
        self::assertSame(['where', ['reorder_cycle_id IN (?)', [11, 12, 13], null]], $calls[6]);
        self::assertSame(['group', ['reorder_cycle_id']], $calls[7]);
    }

    public function testAfterLoadOnAnEmptyPageRunsNoQueries(): void
    {
        $select = $this->createStub(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('joinLeft')->willReturnSelf();

        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->expects(self::never())->method('fetchPairs');
        $connection->expects(self::never())->method('fetchAssoc');

        $this->runAfterLoad($this->buildCollection($connection));
    }

    public function testCountSqlDropsTheCustomerJoinWithoutACustomerFilter(): void
    {
        $select = $this->createMock(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('joinLeft')->willReturnSelf();
        $select->method('getPart')->willReturnMap([
            [Select::GROUP, []],
            [Select::WHERE, []],
            [Select::FROM, ['main_table' => ['joinType' => 'from'], 'customer' => ['joinType' => 'left join']]],
        ]);
        $select->expects(self::once())->method('setPart')
            ->with(Select::FROM, ['main_table' => ['joinType' => 'from']]);

        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($select);

        $this->buildCollection($connection)->getSelectCountSql();
    }
}
