<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\ResourceModel\ReorderCycle;

use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Model\ResourceModel\Db\AbstractDb;
use Ordo\Automation\Model\ResourceModel\ReorderCycle\Collection;
use Ordo\Automation\Test\Unit\Model\ResourceModel\AbstractCollectionTestCase;

class CollectionTest extends AbstractCollectionTestCase
{
    public function testAddDueTodayFilterIsFluent(): void
    {
        [$entityFactory, $logger, $fetchStrategy, $eventManager] = $this->makeCollectionDeps();
        $collection = new Collection($entityFactory, $logger, $fetchStrategy, $eventManager, null, $this->makeResource());

        self::assertSame($collection, $collection->addDueTodayFilter('2026-01-01'));
    }

    public function testAddExpectedSinceFilterKeepsTheGivenDayAndLater(): void
    {
        [$entityFactory, $logger, $fetchStrategy, $eventManager] = $this->makeCollectionDeps();
        $collection = $this->getMockBuilder(Collection::class)
            ->setConstructorArgs([$entityFactory, $logger, $fetchStrategy, $eventManager, null, $this->makeResource()])
            ->onlyMethods(['addFieldToFilter'])
            ->getMock();
        $collection->expects(self::once())->method('addFieldToFilter')
            ->with('next_expected_date', ['gteq' => '2026-01-01'])->willReturnSelf();

        self::assertSame($collection, $collection->addExpectedSinceFilter('2026-01-01'));
    }

    public function testAddNotRemindedSinceLastOrderFilterIsFluent(): void
    {
        [$entityFactory, $logger, $fetchStrategy, $eventManager] = $this->makeCollectionDeps();
        $collection = new Collection($entityFactory, $logger, $fetchStrategy, $eventManager, null, $this->makeResource());

        self::assertSame($collection, $collection->addNotRemindedSinceLastOrderFilter());
    }

    /**
     * The subquery's own SQL is the whole point of this filter - pin it here, since the
     * real-database proof (Test/Integration/ReorderCycleNotRemindedSinceLastOrderFilterTest)
     * isn't part of the mutation run.
     */
    public function testAddNotRemindedSinceLastOrderFilterExcludesCyclesRemindedAfterTheirLastOrder(): void
    {
        $mainSelect = $this->createMock(Select::class);
        $mainSelect->method('from')->willReturnSelf();
        $mainSelect->expects(self::once())->method('where')
            ->with('NOT EXISTS (SELECT reminder subquery)')
            ->willReturnSelf();

        $subSelect = $this->createMock(Select::class);
        $subSelect->expects(self::once())->method('from')
            ->with(
                ['reminder_log' => 'prefixed_ordo_reorder_reminder_log'],
                self::callback(fn (array $columns) => count($columns) === 1 && (string) $columns[0] === '1')
            )
            ->willReturnSelf();
        $whereConditions = [];
        $subSelect->method('where')->willReturnCallback(
            function (string $condition) use ($subSelect, &$whereConditions) {
                $whereConditions[] = $condition;
                return $subSelect;
            }
        );
        $subSelect->method('__toString')->willReturn('SELECT reminder subquery');

        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturnOnConsecutiveCalls($mainSelect, $subSelect);

        $resource = $this->createStub(AbstractDb::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getMainTable')->willReturn('ordo_reorder_cycle');
        $resource->method('getIdFieldName')->willReturn('entity_id');
        $resource->method('getTable')->willReturnCallback(fn (string $table) => 'prefixed_' . $table);

        [$entityFactory, $logger, $fetchStrategy, $eventManager] = $this->makeCollectionDeps();
        $collection = new Collection($entityFactory, $logger, $fetchStrategy, $eventManager, null, $resource);
        $collection->addNotRemindedSinceLastOrderFilter();

        self::assertSame([
            'reminder_log.reorder_cycle_id = main_table.entity_id',
            'reminder_log.sent_at >= DATE_ADD(main_table.last_order_date, INTERVAL 1 DAY)',
        ], $whereConditions);
    }
}
