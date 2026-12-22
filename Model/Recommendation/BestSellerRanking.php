<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Recommendation;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\FlagManager;

/**
 * The store-wide best-seller ranking ProductRecommender pads its recommendations with. It ranks
 * the units ordered per SKU that Model\ProductPerformance\PurchaseCountUpdater keeps in
 * ordo_product_performance (canceled orders excluded), so no order history is summed here. It is
 * computed by Cron\RefreshBestSellerRanking and stored in Magento's `flag` table; storefront
 * requests (the order success page cross-sell, the recommendation content block) and campaign
 * actions only read the stored list. Until the cron has run once the list is empty and the
 * recommendations simply have no best-seller padding.
 *
 * Ties on the units ordered (the common case for a low-volume store, or right after a fresh
 * install - every SKU tied at 1) are broken by the SKU's own newest order line, newest first.
 * Without this, MySQL's tie order for two equal `SUM()` groups is whatever GROUP BY happened
 * to produce (observed as oldest-inserted-row-wins in practice) - a real bug, not just a test
 * nicety: a store's actual best-seller fallback could stay pinned to old, barely-selling
 * SKUs that happened to be entered first, while a genuinely surging-right-now product never
 * displaces them because it hasn't yet out-SOLD the old ones, only out-paced them in recency.
 * Reported directly against a real MFTF run: `StorefrontCrossSellWidgetTest`'s own seed
 * purchase (the store's only sale at the time) still lost this tie against older leftover
 * qty=1 rows from earlier tests in the same CI run, keeping it out of the top self::SIZE/the
 * widget's own small $limit slice.
 */
class BestSellerRanking
{
    public const string FLAG_CODE = 'ordo_automation_best_seller_ranking';

    /** Enough ranked best-sellers that per-customer exclusions rarely exhaust the list. */
    public const int SIZE = 200;

    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly FlagManager $flagManager
    ) {
    }

    /**
     * Recomputes the ranking and stores it.
     *
     * @return int how many SKUs the stored ranking holds
     */
    public function refresh(): int
    {
        $connection = $this->resourceConnection->getConnection();

        // One index entry per SKU ("Using index for group-by"), not one row per order line.
        $newestLines = $connection->select()
            ->from(
                $this->resourceConnection->getTableName('sales_order_item'),
                ['sku', 'newest_item_id' => 'MAX(item_id)']
            )
            ->group('sku');

        $select = $connection->select()
            ->from(['totals' => $this->resourceConnection->getTableName('ordo_product_performance')], ['sku'])
            ->joinInner(['newest' => $newestLines], 'newest.sku = totals.sku', [])
            ->where('totals.purchase_count > ?', 0)
            ->order(['totals.purchase_count DESC', 'newest.newest_item_id DESC'])
            ->limit(self::SIZE);

        $skus = $this->toStrings($connection->fetchCol($select));
        $this->flagManager->saveFlag(self::FLAG_CODE, $skus);

        return count($skus);
    }

    /**
     * The stored ranking, best-selling first - one small read, no order-history scan.
     *
     * @return string[]
     */
    public function getRankedSkus(): array
    {
        $skus = $this->flagManager->getFlagData(self::FLAG_CODE);

        return is_array($skus) ? $this->toStrings($skus) : [];
    }

    /**
     * @param array<mixed> $values
     * @return string[]
     */
    private function toStrings(array $values): array
    {
        $strings = [];
        foreach ($values as $value) {
            if (is_scalar($value)) {
                $strings[] = (string) $value;
            }
        }

        return $strings;
    }
}
