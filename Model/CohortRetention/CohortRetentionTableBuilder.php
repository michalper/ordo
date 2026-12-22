<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\CohortRetention;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;

/**
 * Rebuilds ordo_cohort_retention - the rows the Cohort Retention report grid reads - from the
 * order history, so the grid never groups every order of the store inside an admin request
 * (6 s page + 6 s count on 500k orders). Called nightly by Cron\RecomputeCohortRetention.
 *
 * Same numbers the grid used to compute live (see Model\ResourceModel\CohortRetention\Grid\
 * Collection): a cohort is every registered customer grouped by the calendar month of their first
 * non-canceled order; for each later month, how many of them ordered again. Guest orders have no
 * identity to track repeats against and are left out. Each customer is also counted under the
 * campaign credited with their first order (ordo_campaign_attribution, highest attributed
 * revenue, ties to the lower campaign_id), which backs the grid's "Acquisition Campaign" filter;
 * acquisition_campaign_id 0 holds every customer.
 *
 * Customers are read a page at a time by customer_id (a keyset over the customer_id index), and
 * every count is per customer, so per-page counts simply add up. The table is replaced in one
 * transaction at the end, so the grid never shows a half-built state. retention_rate is computed by
 * the database with the same expression the grid used, so the rounding is identical.
 */
class CohortRetentionTableBuilder
{
    private const string TABLE = 'ordo_cohort_retention';
    private const int CUSTOMER_PAGE_SIZE = 2000;
    private const int INSERT_CHUNK_SIZE = 1000;
    private const int ALL_CUSTOMERS = 0;

    public function __construct(
        private readonly ResourceConnection $resourceConnection
    ) {
    }

    /**
     * @return int rows written
     */
    public function rebuild(): int
    {
        $connection = $this->resourceConnection->getConnection();

        /** @var array<int, array<string, int>> $cohortSizes campaign => cohort month => customers */
        $cohortSizes = [];
        /** @var array<int, array<string, array<int, int>>> $active campaign => cohort => months => customers */
        $active = [];
        $lastCustomerId = 0;

        do {
            /**
             * @var array<int, array{
             *     customer_id: string,
             *     first_order_id: string,
             *     cohort_month: string
             * }> $firstOrders
             */
            $firstOrders = $connection->fetchAll(
                $connection->select()
                    ->from($this->table('sales_order'), [
                        'customer_id',
                        'first_order_id' => new \Zend_Db_Expr('MIN(entity_id)'),
                        'cohort_month' => new \Zend_Db_Expr("DATE_FORMAT(MIN(created_at), '%Y-%m-01')"),
                    ])
                    ->where('state != ?', 'canceled')
                    ->where('customer_id > ?', $lastCustomerId)
                    ->group('customer_id')
                    ->order('customer_id ASC')
                    ->limit(self::CUSTOMER_PAGE_SIZE)
            );
            if ($firstOrders === []) {
                break;
            }

            $pageFrom = $lastCustomerId;
            $lastCustomerId = (int) $firstOrders[count($firstOrders) - 1]['customer_id'];
            $campaignByFirstOrder = $this->acquisitionCampaigns(
                $connection,
                array_column($firstOrders, 'first_order_id')
            );

            /** @var array<int, array{cohort: string, campaigns: list<int>}> $customers */
            $customers = [];
            foreach ($firstOrders as $firstOrder) {
                $campaigns = [self::ALL_CUSTOMERS];
                $campaignId = $campaignByFirstOrder[(int) $firstOrder['first_order_id']] ?? null;
                if ($campaignId !== null) {
                    $campaigns[] = $campaignId;
                }
                $customers[(int) $firstOrder['customer_id']] = [
                    'cohort' => $firstOrder['cohort_month'],
                    'campaigns' => $campaigns,
                ];
                foreach ($campaigns as $campaign) {
                    $cohortSizes[$campaign][$firstOrder['cohort_month']] =
                        ($cohortSizes[$campaign][$firstOrder['cohort_month']] ?? 0) + 1;
                }
            }

            /** @var array<int, array{customer_id: string, order_month: string}> $orderMonths */
            $orderMonths = $connection->fetchAll(
                $connection->select()
                    ->distinct()
                    ->from($this->table('sales_order'), [
                        'customer_id',
                        'order_month' => new \Zend_Db_Expr("DATE_FORMAT(created_at, '%Y-%m-01')"),
                    ])
                    ->where('state != ?', 'canceled')
                    ->where('customer_id > ?', $pageFrom)
                    ->where('customer_id <= ?', $lastCustomerId)
            );
            foreach ($orderMonths as $orderMonth) {
                // A customer whose first order landed between the two queries is left for the
                // next run rather than counted without a cohort.
                $customer = $customers[(int) $orderMonth['customer_id']] ?? null;
                if ($customer === null) {
                    continue;
                }
                $months = $this->monthsBetween($customer['cohort'], $orderMonth['order_month']);
                foreach ($customer['campaigns'] as $campaign) {
                    $active[$campaign][$customer['cohort']][$months] =
                        ($active[$campaign][$customer['cohort']][$months] ?? 0) + 1;
                }
            }
        } while (count($firstOrders) === self::CUSTOMER_PAGE_SIZE);

        $rows = [];
        foreach ($active as $campaign => $cohorts) {
            foreach ($cohorts as $cohort => $monthCounts) {
                foreach ($monthCounts as $months => $activeCustomers) {
                    $rows[] = [
                        'acquisition_campaign_id' => $campaign,
                        'cohort_month' => $cohort,
                        'months_since_first_purchase' => $months,
                        'cohort_size' => $cohortSizes[$campaign][$cohort],
                        'active_customers' => $activeCustomers,
                    ];
                }
            }
        }

        $this->replaceTable($connection, $rows);

        return count($rows);
    }

    /**
     * The campaign credited with each first order: highest attributed revenue, ties to the lower
     * campaign_id - the same pick the grid's acquisition-campaign filter always made.
     *
     * @param array<int, int|string> $firstOrderIds
     * @return array<int, int> first order id => campaign id
     */
    private function acquisitionCampaigns(AdapterInterface $connection, array $firstOrderIds): array
    {
        $ranked = $connection->select()
            ->from($this->table('ordo_campaign_attribution'), [
                'order_id',
                'campaign_id',
                'rn' => new \Zend_Db_Expr(
                    'ROW_NUMBER() OVER (PARTITION BY order_id ORDER BY attributed_revenue DESC, campaign_id ASC)'
                ),
            ])
            ->where('order_id IN (?)', $firstOrderIds);

        /** @var array<int|string, int|string> $pairs */
        $pairs = $connection->fetchPairs(
            $connection->select()
                ->from(['ranked' => $ranked], ['order_id', 'campaign_id'])
                ->where('ranked.rn = ?', 1)
        );

        $campaigns = [];
        foreach ($pairs as $orderId => $campaignId) {
            $campaigns[(int) $orderId] = (int) $campaignId;
        }

        return $campaigns;
    }

    /**
     * Whole calendar months from one 'YYYY-MM-01' month to another (what PERIOD_DIFF() gave).
     */
    private function monthsBetween(string $fromMonth, string $toMonth): int
    {
        return ((int) substr($toMonth, 0, 4) - (int) substr($fromMonth, 0, 4)) * 12
            + (int) substr($toMonth, 5, 2) - (int) substr($fromMonth, 5, 2);
    }

    /**
     * @param list<array<string, int|string>> $rows
     */
    private function replaceTable(AdapterInterface $connection, array $rows): void
    {
        $table = $this->table(self::TABLE);

        $connection->beginTransaction();
        try {
            $connection->delete($table);
            foreach (array_chunk($rows, self::INSERT_CHUNK_SIZE) as $chunk) {
                $connection->insertMultiple($table, $chunk);
            }
            // The exact expression the grid used live, so the rounding is identical.
            $connection->update(
                $table,
                ['retention_rate' => new \Zend_Db_Expr('ROUND((active_customers / cohort_size) * 100, 1)')]
            );
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }
    }

    private function table(string $name): string
    {
        return $this->resourceConnection->getTableName($name);
    }
}
