<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Recommendation;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\FlagManager;

/**
 * The store-wide best-seller ranking ProductRecommender pads its recommendations with. Computing
 * it is a `GROUP BY oi.sku` / `SUM(oi.qty_ordered)` over the whole order history, so it is
 * computed by Cron\RefreshBestSellerRanking and stored in Magento's `flag` table; storefront
 * requests (the order success page cross-sell, the recommendation content block) and campaign
 * actions only read the stored list. Until the cron has run once the list is empty and the
 * recommendations simply have no best-seller padding.
 *
 * Ties on `total_qty` (the common case for a low-volume store, or right after a fresh
 * install - every SKU tied at 1) are broken by the SKU's own most recent sale, newest first.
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

        $select = $connection->select()
            ->from(['o' => $this->resourceConnection->getTableName('sales_order')], [])
            ->joinInner(
                ['oi' => $this->resourceConnection->getTableName('sales_order_item')],
                'oi.order_id = o.entity_id',
                [
                    'sku' => 'oi.sku',
                    'total_qty' => 'SUM(oi.qty_ordered)',
                    'most_recent_sale' => 'MAX(o.created_at)',
                ]
            )
            ->where('o.state != ?', 'canceled')
            ->group('oi.sku')
            ->order(['total_qty DESC', 'most_recent_sale DESC'])
            ->limit(self::SIZE);

        $skus = self::toStrings($connection->fetchCol($select));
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

        return is_array($skus) ? self::toStrings($skus) : [];
    }

    /**
     * @param array<mixed> $values
     * @return string[]
     */
    private static function toStrings(array $values): array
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
