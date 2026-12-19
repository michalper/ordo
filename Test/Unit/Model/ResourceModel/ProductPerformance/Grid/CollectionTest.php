<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\ResourceModel\ProductPerformance\Grid;

use Magento\Framework\App\ObjectManager;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Data\Collection\Db\FetchStrategyInterface;
use Magento\Framework\Data\Collection\EntityFactoryInterface;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Model\ResourceModel\Db\AbstractDb;
use Magento\Framework\ObjectManagerInterface;
use Ordo\Automation\Model\ResourceModel\ProductPerformance\Grid\Collection;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Same technique as RevenueAnalytics\Grid\CollectionTest: each connection->select() call returns
 * a fresh mock in the exact order _initSelect() makes them, joinLeft calls on the main select are
 * recorded (not asserted inline, PHPUnit 10+ dropped withConsecutive).
 */
class CollectionTest extends TestCase
{
    protected function tearDown(): void
    {
        ObjectManager::setInstance($this->createStub(ObjectManagerInterface::class));
    }

    public function testInitSelectReadsStoredViewAndPurchaseCountsWithNullifGuardedAbandonRate(): void
    {
        // A stub, not a mock: assertions on its joinLeft() calls happen manually below via the
        // recorded $joinCalls array (PHPUnit 12 flags a mock with no expectations, and CI fails
        // on that notice).
        $mainSelect = $this->createStub(Select::class);
        $mainSelect->method('from')->willReturnSelf();
        $joinCalls = [];
        $mainSelect->method('joinLeft')->willReturnCallback(
            function (...$args) use (&$joinCalls, $mainSelect) {
                $joinCalls[] = $args;
                return $mainSelect;
            }
        );

        // Every select() is the main select: no sales_order / sales_order_item subselect any more.
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($mainSelect);

        $this->buildAndConstruct($connection)->getSelect();

        self::assertCount(1, $joinCalls);
        self::assertSame(['ordo_pp' => 'ordo_product_performance'], $joinCalls[0][0]);
        self::assertSame('ordo_pp.sku = main_table.sku', $joinCalls[0][1]);
        self::assertSame(
            [
                'view_count' => 'COALESCE(ordo_pp.view_count, 0)',
                'purchase_count' => 'COALESCE(ordo_pp.purchase_count, 0)',
                // A never-viewed product must read as "no data" (NULL), not a 100% abandon rate.
                'abandon_rate' => '1 - (COALESCE(ordo_pp.purchase_count, 0) / NULLIF(COALESCE(ordo_pp.view_count, 0), 0))',
            ],
            array_map('strval', $joinCalls[0][2])
        );
    }

    private function buildAndConstruct(AdapterInterface $connection): Collection
    {
        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(
            static fn ($table) => is_string($table) ? $table : 'catalog_product_entity'
        );

        $resourceModel = $this->createStub(AbstractDb::class);
        $resourceModel->method('getConnection')->willReturn($connection);
        $resourceModel->method('getIdFieldName')->willReturn('entity_id');

        $objectManager = $this->createStub(ObjectManagerInterface::class);
        $objectManager->method('get')->willReturn($resourceConnection);
        $objectManager->method('create')->willReturn($resourceModel);
        ObjectManager::setInstance($objectManager);

        return new Collection(
            $this->createStub(EntityFactoryInterface::class),
            $this->createStub(LoggerInterface::class),
            $this->createStub(FetchStrategyInterface::class),
            $this->createStub(ManagerInterface::class),
            $resourceConnection
        );
    }
}
