<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\ResourceModel\OrderApproval\Grid;

use Magento\Framework\App\ObjectManager;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Data\Collection\Db\FetchStrategyInterface;
use Magento\Framework\Data\Collection\EntityFactoryInterface;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Model\ResourceModel\Db\AbstractDb;
use Magento\Framework\ObjectManagerInterface;
use Ordo\Automation\Model\ResourceModel\OrderApproval\Grid\Collection;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Test/Integration/OrderApprovalsGridStatusTest runs the same list against a real database.
 */
class CollectionTest extends TestCase
{
    private const string STATUS = "IF(main_table.status = 'pending' AND NOT (IF(held_order.state = 'holded',"
        . " held_order.hold_before_status, held_order.status) <=> 'ordo_pending_approval'),"
        . " 'no_longer_waiting', main_table.status)";

    protected function tearDown(): void
    {
        ObjectManager::setInstance($this->createStub(ObjectManagerInterface::class));
    }

    public function testTheStatusComesFromTheOrderAndIsFilteredByTheSameExpression(): void
    {
        $select = $this->createMock(Select::class);
        $select->expects(self::once())->method('from')
            ->with(['main_table' => 'ordo_order_approval'])
            ->willReturnSelf();
        $select->expects(self::once())->method('joinLeft')->with(
            ['held_order' => 'sales_order'],
            'held_order.entity_id = main_table.order_id',
            self::callback(static fn (array $columns): bool => array_map(strval(...), $columns)
                === ['status' => self::STATUS])
        )->willReturnSelf();
        $select->expects(self::once())->method('where')
            ->with(self::STATUS . " = 'pending'", null, Select::TYPE_CONDITION)
            ->willReturnSelf();

        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        // Quoting the expression as if it were a column name would break it.
        $connection->method('quoteIdentifier')->willReturnCallback(
            static fn (mixed $name): string => '`' . (is_string($name) ? $name : '') . '`'
        );
        $connection->method('prepareSqlCondition')->willReturnCallback(
            static fn (string $field, array $condition): string => $field . " = '" . $condition['eq'] . "'"
        );

        $this->collection($connection)->addFieldToFilter('status', ['eq' => 'pending']);
    }

    private function collection(AdapterInterface $connection): Collection
    {
        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnArgument(0);
        $resourceModel = $this->createStub(AbstractDb::class);
        $resourceModel->method('getConnection')->willReturn($connection);
        $resourceModel->method('getIdFieldName')->willReturn('entity_id');
        $resourceModel->method('getTable')->willReturnArgument(0);
        $objectManager = $this->createStub(ObjectManagerInterface::class);
        $objectManager->method('get')->willReturn($resourceConnection);
        $objectManager->method('create')->willReturn($resourceModel);
        ObjectManager::setInstance($objectManager);

        return new Collection(
            $this->createStub(EntityFactoryInterface::class),
            $this->createStub(LoggerInterface::class),
            $this->createStub(FetchStrategyInterface::class),
            $this->createStub(ManagerInterface::class),
            'ordo_order_approval',
            AbstractDb::class
        );
    }
}
