<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Recommendation;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Stdlib\DateTime\DateTime;

/**
 * "Bought together" index behind ProductRecommender's co-purchase signal (docs/adr/0128): for each
 * SKU, the SKUs its recent buyers also bought, ranked by how many of those buyers did.
 *
 * Working this out per customer at request time meant two GROUP BYs over the order history on
 * every storefront cross-sell call (median 5.6 s, worst 23 s on 500k orders), so
 * Cron\RefreshCoPurchaseIndex rebuilds it one SKU at a time and requests only read the stored
 * rows. Every per-SKU rebuild is bounded the same way the live query was: a sample of recent
 * buyers (self::BUYERS_PER_SKU from the latest self::RECENT_ITEMS_PER_SKU order lines) and each
 * buyer's latest self::ITEMS_PER_BUYER order lines, so a best-seller costs the same as a niche
 * product (~50 ms each on the same data).
 */
class CoPurchaseIndex
{
    public const int RELATED_PER_SKU = 20;

    private const int RECENT_ITEMS_PER_SKU = 200;

    private const int BUYERS_PER_SKU = 100;

    private const int ITEMS_PER_BUYER = 30;

    private const int SKU_PAGE_SIZE = 500;

    /** Matches the column length of ordo_product_co_purchase; longer SKUs are skipped. */
    private const int MAX_SKU_LENGTH = 64;

    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly DateTime $dateTime
    ) {
    }

    /**
     * Every SKU that was ever ordered and sorts after $after, in SKU order, read a page at a
     * time over the sales_order_item SKU index.
     *
     * @return \Generator<int, string>
     */
    public function skusAfter(string $after): \Generator
    {
        $connection = $this->resourceConnection->getConnection();
        $table = $this->resourceConnection->getTableName('sales_order_item');

        do {
            $page = $connection->fetchCol(
                $connection->select()
                    ->distinct(true)
                    ->from($table, ['sku'])
                    ->where('sku > ?', $after)
                    ->order('sku ASC')
                    ->limit(self::SKU_PAGE_SIZE)
            );
            foreach ($page as $sku) {
                if (!is_scalar($sku)) {
                    continue;
                }
                $after = (string) $sku;
                yield $after;
            }
        } while (count($page) === self::SKU_PAGE_SIZE);
    }

    /**
     * Replaces the stored related SKUs of $sku with a fresh count.
     *
     * @return int how many related SKUs are stored for it now
     */
    public function refreshSku(string $sku): int
    {
        if ($sku === '' || strlen($sku) > self::MAX_SKU_LENGTH) {
            return 0;
        }

        $connection = $this->resourceConnection->getConnection();
        $table = $this->resourceConnection->getTableName('ordo_product_co_purchase');
        $refreshedAt = $this->dateTime->gmtDate();

        $rows = [];
        foreach ($this->rankRelatedSkus($connection, $sku) as $relatedSku => $buyers) {
            $rows[] = [
                'sku' => $sku,
                'related_sku' => $relatedSku,
                'buyers' => $buyers,
                'refreshed_at' => $refreshedAt,
            ];
        }

        $connection->beginTransaction();
        try {
            $connection->delete($table, ['sku = ?' => $sku]);
            if ($rows !== []) {
                $connection->insertOnDuplicate($table, $rows, ['buyers', 'refreshed_at']);
            }
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }

        return count($rows);
    }

    /**
     * Removes the rows of SKUs a finished rebuild cycle no longer reached (their orders are gone).
     *
     * @return int rows deleted
     */
    public function deleteRefreshedBefore(string $timestamp): int
    {
        return $this->resourceConnection->getConnection()->delete(
            $this->resourceConnection->getTableName('ordo_product_co_purchase'),
            ['refreshed_at < ?' => $timestamp]
        );
    }

    /**
     * The SKUs most often bought together with any of $seedSkus, none of the seeds themselves,
     * strongest first.
     *
     * @param string[] $seedSkus
     * @return string[]
     */
    public function relatedSkus(array $seedSkus, int $limit): array
    {
        if ($seedSkus === [] || $limit <= 0) {
            return [];
        }

        $connection = $this->resourceConnection->getConnection();
        $select = $connection->select();
        $select->from(
            $this->resourceConnection->getTableName('ordo_product_co_purchase'),
            ['related_sku', 'score' => 'SUM(buyers)']
        )
            ->where('sku IN (?)', $seedSkus)
            ->group('related_sku')
            // In HAVING, not WHERE: next to `sku IN` on the same primary key, a WHERE NOT IN
            // makes the optimizer weigh one range per (sku, related_sku) pair - 0.5 s of planning
            // for a customer with 300 SKUs, against 6 ms this way.
            ->having('related_sku NOT IN (?)', $seedSkus);
        $select->order(['score DESC', 'related_sku ASC'])->limit($limit);

        $skus = [];
        foreach ($connection->fetchCol($select) as $sku) {
            if (is_scalar($sku)) {
                $skus[] = (string) $sku;
            }
        }

        return $skus;
    }

    /**
     * @return array<string, int> related SKU => how many sampled buyers bought it, strongest
     *                            first, at most self::RELATED_PER_SKU
     */
    private function rankRelatedSkus(AdapterInterface $connection, string $sku): array
    {
        $buyerIds = $this->recentBuyerIds($connection, $sku);
        if ($buyerIds === []) {
            return [];
        }

        $orderTable = $this->resourceConnection->getTableName('sales_order');
        $itemTable = $this->resourceConnection->getTableName('sales_order_item');
        // One bounded subquery per buyer, so each one walks only that buyer's latest orders over
        // the customer_id index instead of every order of every sampled buyer.
        $perBuyer = [];
        foreach ($buyerIds as $buyerId) {
            $perBuyer[] = $connection->select()
                ->from(['o' => $orderTable], ['customer_id'])
                ->joinInner(['oi' => $itemTable], 'oi.order_id = o.entity_id', ['sku'])
                ->where('o.customer_id = ?', $buyerId)
                ->where('o.state != ?', 'canceled')
                // By order, not by order line: walks the customer_id index backwards and stops
                // early, where sorting by line would read every order of a heavy buyer first.
                ->order('o.entity_id DESC')
                ->limit(self::ITEMS_PER_BUYER);
        }

        $seen = [];
        $counts = [];
        // Parenthesised by hand: each part carries its own ORDER BY/LIMIT, which Select::union()
        // would render bare, and MySQL rejects that.
        $union = implode(' UNION ALL ', array_map(static fn ($part): string => '(' . $part . ')', $perBuyer));
        foreach ($connection->fetchAll($union) as $row) {
            if (!is_array($row) || !is_scalar($row['sku'] ?? null) || !is_scalar($row['customer_id'] ?? null)) {
                continue;
            }
            $relatedSku = (string) $row['sku'];
            $key = $row['customer_id'] . "\0" . $relatedSku;
            if ($relatedSku === $sku || strlen($relatedSku) > self::MAX_SKU_LENGTH || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $counts[$relatedSku] = ($counts[$relatedSku] ?? 0) + 1;
        }

        uksort($counts, static fn (string $a, string $b): int => [$counts[$b], $a] <=> [$counts[$a], $b]);

        return array_slice($counts, 0, self::RELATED_PER_SKU, true);
    }

    /**
     * @return int[] customers behind the latest order lines of $sku, guests and canceled orders
     *               left out
     */
    private function recentBuyerIds(AdapterInterface $connection, string $sku): array
    {
        $recentItems = $connection->select()
            ->from($this->resourceConnection->getTableName('sales_order_item'), ['order_id'])
            ->where('sku = ?', $sku)
            ->order('item_id DESC')
            ->limit(self::RECENT_ITEMS_PER_SKU);

        $buyerIds = [];
        foreach ($connection->fetchCol(
            $connection->select()
                ->distinct(true)
                ->from(['recent' => $recentItems], [])
                ->joinInner(
                    ['o' => $this->resourceConnection->getTableName('sales_order')],
                    'o.entity_id = recent.order_id',
                    ['customer_id']
                )
                ->where('o.customer_id IS NOT NULL')
                ->where('o.state != ?', 'canceled')
                ->limit(self::BUYERS_PER_SKU)
        ) as $buyerId) {
            if (is_numeric($buyerId)) {
                $buyerIds[] = (int) $buyerId;
            }
        }

        return $buyerIds;
    }
}
