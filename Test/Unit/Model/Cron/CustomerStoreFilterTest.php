<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\Cron;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Ordo\Automation\Model\Cron\CustomerStoreFilter;
use PHPUnit\Framework\TestCase;

class CustomerStoreFilterTest extends TestCase
{
    public function testTheQueryIsLimitedToCustomersOfTheStoreViews(): void
    {
        $customers = $this->createMock(Select::class);
        $customers->expects(self::once())->method('from')->with('p_customer_entity', ['entity_id'])->willReturnSelf();
        $customers->expects(self::once())->method('where')->with('store_id IN (?)', [2, 4])->willReturnSelf();
        $customers->method('assemble')->willReturn('SELECT CUSTOMERS');
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($customers);
        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturn('p_customer_entity');

        $select = $this->createMock(Select::class);
        $select->expects(self::once())->method('where')->with('l.customer_id IN (SELECT CUSTOMERS)');

        (new CustomerStoreFilter($resourceConnection))->apply($select, 'l.customer_id', [2, 4]);
    }

    public function testEveryStoreViewLeavesTheQueryAsItIs(): void
    {
        $select = $this->createMock(Select::class);
        $select->expects(self::never())->method('where');

        (new CustomerStoreFilter($this->createStub(ResourceConnection::class)))->apply($select, 'l.customer_id', null);
    }

    public function testAListIsLimitedToCustomersOfTheStoreViews(): void
    {
        $where = [];
        $select = $this->createMock(Select::class);
        $select->expects(self::exactly(2))->method('from')->with('customer_entity', ['entity_id'])->willReturnSelf();
        $select->method('where')->willReturnCallback(
            function (string $condition, array $value) use ($select, &$where): Select {
                $where[] = [$condition, count($value)];

                return $select;
            }
        );
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->method('fetchCol')->willReturnOnConsecutiveCalls(['3', '7'], ['5001']);
        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnArgument(0);

        self::assertSame(
            [3, 7, 5001],
            (new CustomerStoreFilter($resourceConnection))->keep(range(1, 5001), [2])
        );
        self::assertSame(
            [['store_id IN (?)', 1], ['entity_id IN (?)', 5000], ['store_id IN (?)', 1], ['entity_id IN (?)', 1]],
            $where
        );
    }

    public function testEveryStoreViewLeavesTheListAsItIs(): void
    {
        $filter = new CustomerStoreFilter($this->createStub(ResourceConnection::class));

        self::assertSame([3, 7], $filter->keep([3, 7], null));
        self::assertSame([], $filter->keep([], [2]));
    }
}
