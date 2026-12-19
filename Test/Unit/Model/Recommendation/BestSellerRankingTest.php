<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\Recommendation;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\FlagManager;
use Ordo\Automation\Model\Recommendation\BestSellerRanking;
use PHPUnit\Framework\TestCase;

class BestSellerRankingTest extends TestCase
{
    /** @var array<string, list<mixed>> */
    private array $selectCalls = [];

    private function makeSelect(): Select
    {
        $select = $this->createStub(Select::class);
        foreach (['from', 'joinInner', 'where', 'group', 'order', 'limit'] as $method) {
            $select->method($method)->willReturnCallback(function (...$args) use ($select, $method) {
                // The test double also passes each parameter's default - drop the trailing nulls.
                while ($args !== [] && end($args) === null) {
                    array_pop($args);
                }
                $this->selectCalls[$method][] = $args;
                return $select;
            });
        }

        return $select;
    }

    private function makeResourceConnection(AdapterInterface $connection): ResourceConnection
    {
        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => 'prefix_' . $t);

        return $resourceConnection;
    }

    public function testRefreshStoresTheRankedSkusAndReturnsTheirCount(): void
    {
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->method('fetchCol')->willReturn(['SKU-X', 123]);

        $flagManager = $this->createMock(FlagManager::class);
        $flagManager->expects(self::once())->method('saveFlag')
            ->with('ordo_automation_best_seller_ranking', ['SKU-X', '123']);

        $ranking = new BestSellerRanking($this->makeResourceConnection($connection), $flagManager);

        self::assertSame(2, $ranking->refresh());
    }

    /**
     * The ranking query itself, unchanged from when it ran inside every request: non-canceled
     * orders, summed qty per SKU, ties broken by the SKU's most recent sale (see the class
     * docblock for the real MFTF failure that tie-break fixed), top 200.
     */
    public function testRefreshRanksByQtyThenMostRecentSale(): void
    {
        $this->selectCalls = [];
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->method('fetchCol')->willReturn([]);

        $ranking = new BestSellerRanking(
            $this->makeResourceConnection($connection),
            $this->createStub(FlagManager::class)
        );
        $ranking->refresh();

        self::assertSame([[['o' => 'prefix_sales_order'], []]], $this->selectCalls['from']);
        self::assertSame([[
            ['oi' => 'prefix_sales_order_item'],
            'oi.order_id = o.entity_id',
            [
                'sku' => 'oi.sku',
                'total_qty' => 'SUM(oi.qty_ordered)',
                'most_recent_sale' => 'MAX(o.created_at)',
            ],
        ]], $this->selectCalls['joinInner']);
        self::assertSame([['o.state != ?', 'canceled']], $this->selectCalls['where']);
        self::assertSame([['oi.sku']], $this->selectCalls['group']);
        self::assertSame([[['total_qty DESC', 'most_recent_sale DESC']]], $this->selectCalls['order']);
        self::assertSame([[200]], $this->selectCalls['limit']);
    }

    public function testGetRankedSkusReadsTheStoredRankingWithoutQueryingOrders(): void
    {
        $resourceConnection = $this->createMock(ResourceConnection::class);
        $resourceConnection->expects(self::never())->method('getConnection');

        $flagManager = $this->createStub(FlagManager::class);
        $flagManager->method('getFlagData')->willReturnMap([
            ['ordo_automation_best_seller_ranking', ['SKU-X', 42, ['not-a-sku']]],
        ]);

        $ranking = new BestSellerRanking($resourceConnection, $flagManager);

        self::assertSame(['SKU-X', '42'], $ranking->getRankedSkus());
    }

    public function testGetRankedSkusIsEmptyBeforeTheFirstRefresh(): void
    {
        $flagManager = $this->createStub(FlagManager::class);
        $flagManager->method('getFlagData')->willReturn(null);

        $ranking = new BestSellerRanking($this->createStub(ResourceConnection::class), $flagManager);

        self::assertSame([], $ranking->getRankedSkus());
    }
}
