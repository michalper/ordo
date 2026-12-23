<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Recommendation;

use Magento\Framework\App\ResourceConnection;

/**
 * "Customers who bought X also bought Y" — classic co-purchase affinity.
 *
 * Algorithm:
 *  1. Look up the target customer's own purchased SKUs.
 *  2. If they've never ordered, skip straight to the best-sellers fallback (step 4).
 *  3. Read the SKUs most often bought together with any of their own SKUs from the precomputed
 *     "bought together" index (CoPurchaseIndex, rebuilt by Cron\RefreshCoPurchaseIndex),
 *     excluding their own SKUs, ranked by how many sampled buyers bought each one.
 *  4. If step 3 doesn't produce enough SKUs, pad the result with the store's overall
 *     best-sellers (by total qty ordered), excluding SKUs already picked or already owned. The
 *     ranking is precomputed by a cron (see BestSellerRanking), never scanned in this call.
 *
 * Both lists are longer than needed, because products that can't be bought right now are dropped
 * from them (SellableProductFilter).
 *
 * Neither step 3 nor step 4 touches the order history of other customers inside the call: both
 * used to be live aggregates and cost seconds per storefront request on a big store
 * (docs/adr/0128).
 */
class ProductRecommender
{
    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly BestSellerRanking $bestSellerRanking,
        private readonly CoPurchaseIndex $coPurchaseIndex,
        private readonly SellableProductFilter $sellableProductFilter
    ) {
    }

    /**
     * @return string[] SKUs, deduplicated, at most $limit entries, co-purchase results first,
     *                   best-seller padding after
     */
    public function getRecommendedSkus(int $customerId, int $limit = 4): array
    {
        if ($limit <= 0) {
            return [];
        }

        $ownSkus = $this->ownSkus($customerId);

        $recommended = [];
        if ($ownSkus !== []) {
            $related = $this->coPurchaseIndex->relatedSkus($ownSkus, $limit + CoPurchaseIndex::RELATED_PER_SKU);
            $recommended = array_slice($this->sellableProductFilter->filter($related), 0, $limit);
        }

        if (count($recommended) < $limit) {
            $exclude = array_merge($ownSkus, $recommended);
            $needed = $limit - count($recommended);
            $recommended = array_merge($recommended, $this->bestSellerSkus($exclude, $needed));
        }

        return array_slice(array_values(array_unique($recommended)), 0, $limit);
    }

    /**
     * @return string[]
     */
    private function ownSkus(int $customerId): array
    {
        if ($customerId <= 0) {
            return [];
        }

        $connection = $this->resourceConnection->getConnection();
        $select = $connection->select()
            ->from(['o' => $this->resourceConnection->getTableName('sales_order')], [])
            ->joinInner(
                ['oi' => $this->resourceConnection->getTableName('sales_order_item')],
                'oi.order_id = o.entity_id',
                ['sku' => 'oi.sku']
            )
            ->where('o.customer_id = ?', $customerId)
            ->where('o.state != ?', 'canceled')
            ->distinct(true);

        return array_map('strval', $connection->fetchCol($select));
    }

    /**
     * @param string[] $exclude
     * @return string[]
     */
    private function bestSellerSkus(array $exclude, int $limit): array
    {
        // No guard for $limit<=0 here — the only caller (getRecommendedSkus()) computes
        // $limit as `$limit - count($recommended)` inside an `if (count($recommended) < $limit)`
        // block, so it's always positive by the time it gets here.
        $excludeSet = array_flip($exclude);
        $ranked = array_filter(
            $this->bestSellerRanking->getRankedSkus(),
            static fn (string $sku): bool => !isset($excludeSet[$sku])
        );

        return array_slice($this->sellableProductFilter->filter(array_values($ranked)), 0, $limit);
    }
}
