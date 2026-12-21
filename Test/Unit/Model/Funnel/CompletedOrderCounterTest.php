<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\Funnel;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\DB\Statement\Pdo\Mysql as Statement;
use Ordo\Automation\Model\Funnel\CompletedOrderCounter;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
class CompletedOrderCounterTest extends TestCase
{
    /** @var list<array<string, mixed>> what each select was built with, in creation order */
    private array $selects = [];

    public function testRecountsTheWindowFromOneGroupedOrderScanWrittenBackByUpdateJoin(): void
    {
        $connection = $this->makeConnection(28);

        self::assertSame(28, $this->makeCounter($connection)->recount('2026-11-21'));

        [$orders, $stats] = $this->selects;
        self::assertSame([
            ['customer_id IS NOT NULL', null],
            ['state != ?', 'canceled'],
            ['created_at >= ?', '2026-11-21'],
        ], $orders['where']);
        self::assertSame([['stats.date >= ?', '2026-11-21']], $stats['where']);
        self::assertSame('orders.day = stats.date', $stats['joinLeft'][1]);
        self::assertSame(
            ['completed_order_visitors' => 'COALESCE(orders.customers, 0)'],
            array_map('strval', $stats['columns'])
        );
    }

    public function testRecountsEveryDayWithoutADate(): void
    {
        $this->makeCounter($this->makeConnection(400))->recount(null);

        [$orders, $stats] = $this->selects;
        self::assertCount(2, $orders['where']);
        self::assertSame([], $stats['where']);
    }

    private function makeConnection(int $rowCount): AdapterInterface
    {
        $statement = $this->createStub(Statement::class);
        $statement->method('rowCount')->willReturn($rowCount);

        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturnCallback(fn (): Select => $this->makeSelect());
        $connection->expects(self::once())->method('updateFromSelect')
            ->with(self::isInstanceOf(Select::class), ['stats' => 'ordo_funnel_daily_stats'])
            ->willReturn('UPDATE ...');
        $connection->expects(self::once())->method('query')->with('UPDATE ...')->willReturn($statement);

        return $connection;
    }

    private function makeSelect(): Select
    {
        $index = count($this->selects);
        $this->selects[$index] = ['where' => [], 'joinLeft' => null, 'columns' => []];
        $select = $this->createStub(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('group')->willReturnSelf();
        $select->method('where')->willReturnCallback(function (string $cond, mixed $value = null) use ($index, $select) {
            $this->selects[$index]['where'][] = [$cond, $value];

            return $select;
        });
        $select->method('joinLeft')->willReturnCallback(function (mixed ...$args) use ($index, $select) {
            $this->selects[$index]['joinLeft'] = $args;

            return $select;
        });
        $select->method('columns')->willReturnCallback(function (mixed $columns) use ($index, $select) {
            $this->selects[$index]['columns'] = (array) $columns;

            return $select;
        });

        return $select;
    }

    private function makeCounter(AdapterInterface $connection): CompletedOrderCounter
    {
        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(static fn (string $t): string => $t);

        return new CompletedOrderCounter($resourceConnection);
    }
}
