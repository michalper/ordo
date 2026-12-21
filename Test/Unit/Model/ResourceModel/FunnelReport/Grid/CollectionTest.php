<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\ResourceModel\FunnelReport\Grid;

use Magento\Framework\App\ObjectManager;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Data\Collection\Db\FetchStrategyInterface;
use Magento\Framework\Data\Collection\EntityFactoryInterface;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Model\ResourceModel\Db\AbstractDb;
use Magento\Framework\ObjectManagerInterface;
use Ordo\Automation\Model\ResourceModel\FunnelReport\Grid\Collection;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Same ObjectManager-singleton-stubbing technique MessageLog/CohortRetention's own Grid\
 * CollectionTest already establish for a SearchResult-based grid collection - see either test's
 * own docblock for why.
 */
class CollectionTest extends TestCase
{
    /** @var list<array<mixed>> */
    private array $joins = [];

    /** @var array<mixed> */
    private array $columns = [];

    protected function tearDown(): void
    {
        ObjectManager::setInstance($this->createStub(ObjectManagerInterface::class));
    }

    private function buildCollection(AdapterInterface $connection): Collection
    {
        $select = $this->createStub(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('where')->willReturnSelf();
        $select->method('group')->willReturnSelf();
        $select->method('joinLeft')->willReturnCallback(function (mixed ...$args) use ($select): Select {
            $this->joins[] = $args;

            return $select;
        });
        $select->method('columns')->willReturnCallback(function (mixed $columns) use ($select): Select {
            $this->columns = array_merge($this->columns, (array) $columns);

            return $select;
        });
        $select->method('assemble')->willReturn('SELECT 1');

        $connection->method('select')->willReturn($select);

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(
            static fn ($table) => is_string($table) ? $table : 'ordo_funnel_daily_stats'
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
            'ordo_funnel_daily_stats',
            null,
            'entity_id'
        );
        // _initSelect() runs lazily on first getSelect().
        $collection->getSelect();

        return $collection;
    }

    /**
     * The completed-order stage is a stored column now (docs/adr/0129): the grid must read it
     * straight from main_table and never join or group sales_order on load.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testCompletedOrderStageIsReadFromTheStoredColumnWithoutJoiningOrders(): void
    {
        $this->buildCollection($this->createStub(AdapterInterface::class));

        self::assertSame([], $this->joins);
        self::assertStringContainsString(
            'main_table.completed_order_visitors / NULLIF(main_table.checkout_start_visitors, 0)',
            (string) ($this->columns['completed_order_drop_off_rate'] ?? '')
        );
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testAddFieldToFilterOtherFieldDelegatesToParentWithoutQualifying(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('quoteIdentifier')->willReturnArgument(0);
        $connection->expects(self::once())->method('prepareSqlCondition')
            ->with('product_view_visitors', ['gt' => 10])
            ->willReturn('product_view_visitors > 10');

        $collection = $this->buildCollection($connection);

        $result = $collection->addFieldToFilter('product_view_visitors', ['gt' => 10]);

        self::assertSame($collection, $result);
    }
}
