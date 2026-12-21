<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\ResourceModel\CampaignComparison\Grid;

use Magento\Framework\App\ObjectManager;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Data\Collection\Db\FetchStrategyInterface;
use Magento\Framework\Data\Collection\EntityFactoryInterface;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Model\ResourceModel\Db\AbstractDb;
use Magento\Framework\ObjectManagerInterface;
use Ordo\Automation\Model\ResourceModel\CampaignComparison\Grid\Collection;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The grid reads ordo_campaign_stats (docs/adr/0130): one LEFT JOIN, no aggregation of its own.
 */
class CollectionTest extends TestCase
{
    protected function tearDown(): void
    {
        ObjectManager::setInstance($this->createStub(ObjectManagerInterface::class));
    }

    public function testInitSelectJoinsOnlyTheStoredCampaignStats(): void
    {
        $mainSelect = $this->createMock(Select::class);
        $mainSelect->method('from')->willReturnSelf();
        $mainSelect->expects(self::once())->method('joinLeft')->with(
            ['stats' => 'ordo_campaign_stats'],
            'stats.campaign_id = main_table.entity_id',
            []
        )->willReturnSelf();
        $mainSelect->expects(self::never())->method('group');
        $columnsArg = null;
        $mainSelect->expects(self::once())->method('columns')->willReturnCallback(
            function ($cols) use (&$columnsArg, $mainSelect) {
                $columnsArg = $cols;
                return $mainSelect;
            }
        );

        $connection = $this->createStub(AdapterInterface::class);
        // SearchResult::__construct() reaches connection->select() twice before _initSelect();
        // both must be the same select. No further select (no derived aggregate) may be built.
        $connection->method('select')->willReturnOnConsecutiveCalls($mainSelect, $mainSelect);

        $this->buildAndConstruct($connection);

        self::assertSame('COALESCE(stats.sent, 0)', (string) $columnsArg['sent']);
        self::assertSame('COALESCE(stats.converted, 0)', (string) $columnsArg['converted']);
        self::assertSame(
            'CASE WHEN COALESCE(stats.sent, 0) > 0 THEN ROUND((stats.converted / stats.sent) * 100, 1) ELSE 0 END',
            (string) $columnsArg['conversion_rate']
        );
        self::assertSame('COALESCE(stats.revenue, 0)', (string) $columnsArg['revenue']);
        self::assertSame('stats.avg_converted_clv', $columnsArg['avg_converted_clv']);
    }

    private function buildAndConstruct(AdapterInterface $connection): Collection
    {
        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(
            static fn ($table) => is_string($table) ? $table : 'ordo_campaign'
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
