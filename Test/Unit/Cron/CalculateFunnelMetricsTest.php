<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Cron;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Ordo\Automation\Cron\CalculateFunnelMetrics;
use Ordo\Automation\Model\Funnel\CompletedOrderCounter;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class CalculateFunnelMetricsTest extends TestCase
{
    use MakesCronRunLoggerTrait;

    private ?CompletedOrderCounter $completedOrderCounter = null;

    private function makeSelect(): Select
    {
        $select = $this->createStub(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('where')->willReturnSelf();

        return $select;
    }

    private function makeCron(AdapterInterface $connection, LoggerInterface $logger): CalculateFunnelMetrics
    {
        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        return new CalculateFunnelMetrics(
            $resourceConnection,
            $this->makeCronRunLogger($logger),
            $this->completedOrderCounter ?? $this->createStub(CompletedOrderCounter::class)
        );
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteCountsEachStageForTheSettledDateAndUpserts(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        // Three countDistinctCustomers() calls (product_view, cart_add, checkout_start), in that
        // order - see the cron's own execute() method.
        $connection->method('fetchOne')->willReturnOnConsecutiveCalls(50, 20, 12);
        $connection->method('quoteIdentifier')->willReturnArgument(0);

        $insertArgs = null;
        $connection->expects(self::once())->method('query')->willReturnCallback(
            function (string $sql, array $bind) use (&$insertArgs) {
                $insertArgs = $bind;
                return null;
            }
        );

        $expectedDate = date('Y-m-d', (int) strtotime('-2 days'));

        $this->completedOrderCounter = $this->createMock(CompletedOrderCounter::class);
        $this->completedOrderCounter->expects(self::once())->method('recount')
            ->with(date('Y-m-d', (int) strtotime('-30 days')))
            ->willReturn(28);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')->with(self::stringContains(
            "recomputed funnel stats for {$expectedDate}: 50 product_view, 20 cart_add, 12 checkout_start; "
                . 'completed orders changed on 28 day(s)'
        ));

        $this->makeCron($connection, $logger)->execute();

        self::assertSame([$expectedDate, 50, 20, 12], $insertArgs);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteWritesZeroesWhenNoEventsExistForTheSettledDate(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->method('fetchOne')->willReturn(0);
        $connection->method('quoteIdentifier')->willReturnArgument(0);
        $connection->expects(self::once())->method('query');

        $logger = $this->createStub(LoggerInterface::class);

        $this->makeCron($connection, $logger)->execute();
    }
}
