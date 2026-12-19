<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\ResourceModel\Rfm\Grid;

use Magento\Framework\App\ObjectManager;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Data\Collection\Db\FetchStrategyInterface;
use Magento\Framework\Data\Collection\EntityFactoryInterface;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\ObjectManagerInterface;
use Ordo\Automation\Model\ResourceModel\Rfm\Grid\Collection;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Same ObjectManager-singleton technique as
 * Test\Unit\Model\ResourceModel\Campaign\Grid\CollectionTest — SearchResult resolves its
 * ResourceConnection through the global instance during construction, so it has to be stubbed
 * for the duration of the test and restored afterwards.
 */
class CollectionTest extends TestCase
{
    protected function tearDown(): void
    {
        ObjectManager::setInstance($this->createStub(ObjectManagerInterface::class));
    }

    public function testInitSelectLeftJoinsTheStoredScoresInsteadOfAggregatingOrders(): void
    {
        $mainSelect = $this->createMock(Select::class);
        $mainSelect->method('from')->willReturnSelf();

        $joinArgs = null;
        $mainSelect->expects(self::once())->method('joinLeft')->willReturnCallback(
            function ($name, $cond, $cols) use (&$joinArgs, $mainSelect) {
                $joinArgs = [$name, $cond, $cols];
                return $mainSelect;
            }
        );

        // Every select() call returns the main select: the grid builds no subselect or wrapper
        // any more - nothing over sales_order runs in the request.
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($mainSelect);

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        // SearchResult::__construct() calls setMainTable(true) once before the real table name,
        // so this stub must tolerate a non-string first call.
        $resourceConnection->method('getTableName')->willReturnCallback(
            static fn ($table) => is_string($table) ? 'prefix_' . $table : 'customer_entity'
        );

        $objectManager = $this->createStub(ObjectManagerInterface::class);
        $objectManager->method('get')->willReturn($resourceConnection);
        ObjectManager::setInstance($objectManager);

        $collection = new Collection(
            $this->createStub(EntityFactoryInterface::class),
            $this->createStub(LoggerInterface::class),
            $this->createStub(FetchStrategyInterface::class),
            $this->createStub(ManagerInterface::class),
            $resourceConnection
        );
        // _initSelect() runs lazily on first getSelect().
        self::assertSame($mainSelect, $collection->getSelect());

        self::assertNotNull($joinArgs);
        self::assertSame(['rfm_score' => 'prefix_ordo_customer_rfm_score'], $joinArgs[0]);
        self::assertSame('rfm_score.customer_id = main_table.entity_id', $joinArgs[1]);
        self::assertSame(
            [
                'frequency' => 'rfm_score.frequency',
                'monetary' => 'rfm_score.monetary',
                'last_order_at' => 'rfm_score.last_order_at',
                'recency_days' => 'DATEDIFF(NOW(), rfm_score.last_order_at)',
                'recency_quintile' => 'rfm_score.recency_quintile',
                'frequency_quintile' => 'rfm_score.frequency_quintile',
                'monetary_quintile' => 'rfm_score.monetary_quintile',
                'rfm_score' => 'CONCAT(rfm_score.recency_quintile, rfm_score.frequency_quintile, '
                    . 'rfm_score.monetary_quintile)',
            ],
            array_map('strval', $joinArgs[2])
        );
        self::assertInstanceOf(\Zend_Db_Expr::class, $joinArgs[2]['recency_days']);
        self::assertInstanceOf(\Zend_Db_Expr::class, $joinArgs[2]['rfm_score']);
    }
}
