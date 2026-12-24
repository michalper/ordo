<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\ProductPerformance;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;

/**
 * The Product Performance report's abandon rate: the share of a product's views in the last days
 * that did not end in an order. The stored totals can't give it: purchases go back to the store's
 * first order and count units, views start when tracking was switched on (docs/adr/0167).
 *
 * Called by Cron\CalculateProductPerformance. It reads first and writes separately, so
 * new orders and events never wait for it.
 */
class AbandonRateUpdater
{
    private const string TABLE = 'ordo_product_performance';
    /** Not longer than the default "delete events after" setting; the grid's column label says it too. */
    private const int DAYS = 7;
    private const int CHUNK_SIZE = 1000;
    private const int MAX_SKU_LENGTH = 64;

    public function __construct(private readonly ResourceConnection $resourceConnection)
    {
    }

    /**
     * @return int how many products have a rate now
     */
    public function update(): int
    {
        $connection = $this->resourceConnection->getConnection();
        $views = $this->views($connection);
        // Tracking switched on (or its events deleted) less than DAYS ago: orders from before the
        // first view we know have no views to compare with.
        $orders = $views === [] ? [] : $this->orders($connection, min(array_column($views, 'first_view')));

        $rows = [];
        foreach ($views as $view) {
            $sku = $view['sku'];
            // More orders than views is possible, for example repeat orders placed without opening
            // the product page. Nobody abandoned the product then.
            $rate = max(0.0, 1 - ($orders[$sku] ?? 0) / $view['views']);
            $rows[] = ['sku' => $sku, 'abandon_rate' => round($rate * 100, 1)];
        }
        $this->store($connection, $rows);

        return count($rows);
    }

    /**
     * @return list<array{sku: string, views: int, first_view: string}>
     */
    private function views(AdapterInterface $connection): array
    {
        $select = $connection->select()
            ->from(
                $this->resourceConnection->getTableName('ordo_visitor_event'),
                ['sku' => 'event_key', 'views' => 'COUNT(*)', 'first_view' => 'MIN(created_at)']
            )
            ->where('event_type = ?', 'product_view')
            ->where('CHAR_LENGTH(event_key) BETWEEN 1 AND ?', self::MAX_SKU_LENGTH)
            ->where('created_at >= NOW() - INTERVAL ? DAY', self::DAYS)
            ->group('event_key');

        /** @var list<array{sku: string, views: int|string, first_view: string}> $rows */
        $rows = $connection->fetchAll($select);

        return array_map(
            static fn (array $row): array => ['views' => (int) $row['views']] + $row,
            $rows
        );
    }

    /**
     * Orders per product since the given time. By product id, not by the order line's SKU: the line
     * of a configurable product carries the chosen variant's SKU, but the customer viewed the
     * configurable product.
     *
     * @return array<int|string, int> SKU => orders
     */
    private function orders(AdapterInterface $connection, string $since): array
    {
        $select = $connection->select()
            ->from(['o' => $this->resourceConnection->getTableName('sales_order')], [])
            ->joinInner(
                ['oi' => $this->resourceConnection->getTableName('sales_order_item')],
                'oi.order_id = o.entity_id',
                []
            )
            ->joinInner(
                ['product' => $this->resourceConnection->getTableName('catalog_product_entity')],
                'product.entity_id = oi.product_id',
                ['sku', 'orders' => 'COUNT(DISTINCT o.entity_id)']
            )
            ->where('o.created_at >= ?', $since)
            ->where('o.state != ?', 'canceled')
            ->group('product.sku');

        /** @var array<int|string, int|string> $orders */
        $orders = $connection->fetchPairs($select);

        return array_map(static fn (int|string $count): int => (int) $count, $orders);
    }

    /**
     * @param list<array{sku: string, abandon_rate: float}> $rows
     */
    private function store(AdapterInterface $connection, array $rows): void
    {
        $table = $this->resourceConnection->getTableName(self::TABLE);
        $connection->beginTransaction();
        try {
            // A product nobody viewed lately has no rate.
            $connection->update($table, ['abandon_rate' => null], 'abandon_rate IS NOT NULL');
            foreach (array_chunk($rows, self::CHUNK_SIZE) as $chunk) {
                $connection->insertOnDuplicate($table, $chunk, ['abandon_rate']);
            }
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }
    }
}
