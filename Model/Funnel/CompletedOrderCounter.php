<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Funnel;

use Magento\Framework\App\ResourceConnection;

/**
 * Fills ordo_funnel_daily_stats.completed_order_visitors, the last funnel stage: how many
 * distinct registered customers placed a non-canceled order that day (docs/adr/0031 for the
 * registered-only scope, docs/adr/0129 for why it is stored rather than joined live).
 *
 * Cron\CalculateFunnelMetrics recounts the last self::RECOUNT_DAYS days on every run, one
 * GROUP BY over that range of the sales_order created_at index, so an order canceled within that
 * window drops out of its day; Setup\Patch\Data\BackfillFunnelCompletedOrders counts every day
 * once on install.
 */
class CompletedOrderCounter
{
    public const int RECOUNT_DAYS = 30;

    public function __construct(
        private readonly ResourceConnection $resourceConnection
    ) {
    }

    /**
     * Recounts every stats row dated $fromDate or later, or every row when $fromDate is null.
     *
     * @return int stats rows whose count changed
     */
    public function recount(?string $fromDate): int
    {
        $connection = $this->resourceConnection->getConnection();
        $statsTable = $this->resourceConnection->getTableName('ordo_funnel_daily_stats');

        $orders = $connection->select()
            ->from($this->resourceConnection->getTableName('sales_order'), [
                'day' => new \Zend_Db_Expr('DATE(created_at)'),
                'customers' => new \Zend_Db_Expr('COUNT(DISTINCT customer_id)'),
            ])
            ->where('customer_id IS NOT NULL')
            ->where('state != ?', 'canceled')
            ->group(new \Zend_Db_Expr('DATE(created_at)'));
        $stats = $connection->select()
            ->joinLeft(['orders' => $orders], 'orders.day = stats.date', [])
            ->columns(['completed_order_visitors' => new \Zend_Db_Expr('COALESCE(orders.customers, 0)')]);
        if ($fromDate !== null) {
            $orders->where('created_at >= ?', $fromDate);
            $stats->where('stats.date >= ?', $fromDate);
        }

        return (int) $connection->query(
            $connection->updateFromSelect($stats, ['stats' => $statsTable])
        )->rowCount();
    }
}
