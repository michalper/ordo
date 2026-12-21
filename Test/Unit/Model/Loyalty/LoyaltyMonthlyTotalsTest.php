<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\Loyalty;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Ordo\Automation\Model\Loyalty\LoyaltyMonthlyTotals;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class LoyaltyMonthlyTotalsTest extends TestCase
{
    private AdapterInterface&MockObject $connection;

    private Select&MockObject $monthly;

    private Select&MockObject $count;

    protected function setUp(): void
    {
        $this->connection = $this->createMock(AdapterInterface::class);
        $this->monthly = $this->createMock(Select::class);
        $this->count = $this->createMock(Select::class);
        $this->connection->method('select')->willReturnOnConsecutiveCalls($this->monthly, $this->count);
    }

    public function testRebuildsEveryMonthFromTheLedgerInOneTransaction(): void
    {
        $monthlyCols = null;
        $this->monthly->expects(self::once())->method('from')->willReturnCallback(
            function (string $table, array $cols) use (&$monthlyCols): Select {
                self::assertSame('ordo_loyalty_points_ledger', $table);
                $monthlyCols = $cols;

                return $this->monthly;
            }
        );
        $this->monthly->expects(self::once())->method('group')->with('month')->willReturnSelf();
        $this->count->expects(self::once())->method('from')
            ->with('ordo_loyalty_points_monthly', self::callback(static fn (array $c): bool => (string) $c[0] === 'COUNT(*)'))
            ->willReturnSelf();

        $order = [];
        $this->connection->expects(self::once())->method('beginTransaction')
            ->willReturnCallback(function () use (&$order) {
                $order[] = 'begin';

                return $this->connection;
            });
        $this->connection->expects(self::once())->method('delete')->with('ordo_loyalty_points_monthly')
            ->willReturnCallback(function () use (&$order): int {
                $order[] = 'delete';

                return 3;
            });
        $this->connection->expects(self::once())->method('insertFromSelect')
            ->with($this->monthly, 'ordo_loyalty_points_monthly', ['month', 'earned', 'redeemed', 'expired', 'net'])
            ->willReturn('INSERT_SQL');
        $this->connection->expects(self::once())->method('query')->with('INSERT_SQL')
            ->willReturnCallback(function () use (&$order) {
                $order[] = 'insert';

                return $this->createStub(\Zend_Db_Statement_Interface::class);
            });
        $this->connection->expects(self::once())->method('fetchOne')->with($this->count)->willReturn('37');
        $this->connection->expects(self::once())->method('commit')
            ->willReturnCallback(function () use (&$order) {
                $order[] = 'commit';

                return $this->connection;
            });
        $this->connection->expects(self::never())->method('rollBack');

        self::assertSame(37, $this->totals()->recount());
        self::assertSame(['begin', 'delete', 'insert', 'commit'], $order);

        self::assertSame("DATE_FORMAT(created_at, '%Y-%m-01')", (string) $monthlyCols['month']);
        self::assertSame(
            "SUM(CASE WHEN type = 'earn' THEN points_delta ELSE 0 END)",
            (string) $monthlyCols['earned']
        );
        self::assertSame(
            "SUM(CASE WHEN type = 'redeem' THEN -points_delta ELSE 0 END)",
            (string) $monthlyCols['redeemed']
        );
        self::assertSame(
            "SUM(CASE WHEN type = 'expire' THEN -points_delta ELSE 0 END)",
            (string) $monthlyCols['expired']
        );
        self::assertSame('SUM(points_delta)', (string) $monthlyCols['net']);
    }

    public function testAFailedRebuildRollsBackAndKeepsTheOldTotals(): void
    {
        $this->monthly->expects(self::once())->method('from')->willReturnSelf();
        $this->monthly->expects(self::once())->method('group')->willReturnSelf();
        $this->count->expects(self::never())->method('from');
        $this->connection->method('insertFromSelect')->willReturn('INSERT_SQL');
        $this->connection->method('query')->willThrowException(new \RuntimeException('lock wait timeout'));
        $this->connection->expects(self::once())->method('rollBack');
        $this->connection->expects(self::never())->method('commit');

        $this->expectExceptionMessage('lock wait timeout');
        $this->totals()->recount();
    }

    private function totals(): LoyaltyMonthlyTotals
    {
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($this->connection);
        $resource->method('getTableName')->willReturnArgument(0);

        return new LoyaltyMonthlyTotals($resource);
    }
}
