<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Cron;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\FlagManager;
use Ordo\Automation\Cron\CalculateProductPerformance;
use Ordo\Automation\Model\ProductPerformance\AbandonRateUpdater;
use Ordo\Automation\Model\ProductPerformance\PurchaseCountUpdater;
use Psr\Log\LoggerInterface;
use PHPUnit\Framework\TestCase;

class CalculateProductPerformanceTest extends TestCase
{
    use MakesCronRunLoggerTrait;

    private function makeSelect(): Select
    {
        $select = $this->createStub(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('where')->willReturnSelf();
        $select->method('order')->willReturnSelf();
        $select->method('limit')->willReturnSelf();

        return $select;
    }

    private function makeCron(
        AdapterInterface $connection,
        LoggerInterface $logger,
        FlagManager $flagManager,
        ?PurchaseCountUpdater $purchaseCountUpdater = null
    ): CalculateProductPerformance {
        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        if ($purchaseCountUpdater === null) {
            $purchaseCountUpdater = $this->createStub(PurchaseCountUpdater::class);
            $purchaseCountUpdater->method('update')->willReturn(['orders' => 0, 'recounted_skus' => 0]);
        }

        $abandonRateUpdater = $this->createStub(AbandonRateUpdater::class);
        $abandonRateUpdater->method('update')->willReturn(7);

        return new CalculateProductPerformance(
            $resourceConnection,
            $flagManager,
            $this->makeCronRunLogger($logger),
            $purchaseCountUpdater,
            $abandonRateUpdater
        );
    }

    public function testExecuteDoesNothingWhenThereAreNoNewEvents(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->method('fetchAll')->willReturn([]);
        $connection->expects(self::never())->method('insertOnDuplicate');

        $flagManager = $this->createMock(FlagManager::class);
        $flagManager->method('getFlagData')->willReturn(0);
        $flagManager->expects(self::never())->method('saveFlag');

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')->with(self::stringContains('0 product view'));

        $this->makeCron($connection, $logger, $flagManager)->execute();
    }

    public function testExecuteUpsertsViewCountsPerSkuAndAdvancesTheWatermark(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->method('fetchAll')->willReturn([
            ['entity_id' => 10, 'event_key' => 'SKU-A'],
            ['entity_id' => 11, 'event_key' => 'SKU-B'],
            ['entity_id' => 12, 'event_key' => 'SKU-A'],
            ['entity_id' => 13, 'event_key' => '1001'],
        ]);
        // One upsert for the whole batch, adding to (not overwriting) each stored count; a numeric
        // SKU stays a string.
        $connection->expects(self::once())->method('insertOnDuplicate')->with(
            'ordo_product_performance',
            [
                ['sku' => 'SKU-A', 'view_count' => 2],
                ['sku' => 'SKU-B', 'view_count' => 1],
                ['sku' => '1001', 'view_count' => 1],
            ],
            self::callback(static function (array $fields): bool {
                self::assertSame(['view_count'], array_keys($fields));
                self::assertInstanceOf(\Zend_Db_Expr::class, $fields['view_count']);
                self::assertSame('view_count + VALUES(view_count)', (string) $fields['view_count']);
                return true;
            })
        );
        $connection->expects(self::never())->method('query');

        $flagManager = $this->createMock(FlagManager::class);
        $flagManager->method('getFlagData')->willReturn(0);
        $flagManager->expects(self::once())->method('saveFlag')->with(self::anything(), 13);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')->with(self::stringContains(
            'counted 4 product view(s), 0 new order(s), recounted 0 SKU(s) after cancellations, '
            . 'updated the abandon rate of 7 product(s)'
        ));

        $this->makeCron($connection, $logger, $flagManager)->execute();
    }

    public function testExecuteReadsNewEventsPastThePersistedWatermark(): void
    {
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->method('fetchAll')->willReturn([]);

        $flagManager = $this->createMock(FlagManager::class);
        $flagManager->expects(self::once())->method('getFlagData')->willReturn(42);

        $logger = $this->createStub(LoggerInterface::class);

        $this->makeCron($connection, $logger, $flagManager)->execute();
    }

    public function testExecuteAlsoUpdatesStoredPurchaseCountsAndReportsThemInTheRunSummary(): void
    {
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->method('fetchAll')->willReturn([]);

        $flagManager = $this->createStub(FlagManager::class);
        $flagManager->method('getFlagData')->willReturn(0);

        $purchaseCountUpdater = $this->createMock(PurchaseCountUpdater::class);
        $purchaseCountUpdater->expects(self::once())->method('update')
            ->willReturn(['orders' => 42, 'recounted_skus' => 3]);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')->with(self::stringContains(
            'counted 0 product view(s), 42 new order(s), recounted 3 SKU(s) after cancellations'
        ));

        $this->makeCron($connection, $logger, $flagManager, $purchaseCountUpdater)->execute();
    }
}
