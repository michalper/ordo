<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\ChurnRisk;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Stdlib\DateTime\DateTime;

/**
 * "Churn risk ratio" for a customer: days elapsed since their last non-canceled order, divided
 * by the median interval between their own past orders (any SKU, unlike
 * Model\ReorderCycle\ReorderCycleDriftCalculator, which only has a ratio for a customer with an
 * already-detected per-(customer, sku) cyclical pattern — Cron\CalculateReorderCycle requires a
 * configurable minimum number of orders of the *same* SKU before it writes a row at all, so an
 * irregular or mixed-basket buyer never gets one). 1.0 means exactly on their own historical
 * schedule; above 1.0 means already running later than that pattern predicts. A customer needs
 * at least 2 non-canceled orders to have a baseline to drift from at all — one order has no
 * interval to measure, so this fails closed for them, same "no data to compare against"
 * reasoning as RfmCalculator::getRecencyDays() and ReorderCycleDriftCalculator.
 */
class ChurnRiskCalculator
{
    /**
     * Per-process snapshot cache for getChurnRiskRatiosForAllCustomers(), reset only via
     * resetSnapshotCache() — same lifecycle as RfmCalculator::$aggregatesSnapshot and
     * ReorderCycleDriftCalculator::$driftRatiosSnapshot, driven by
     * Segment\SegmentMemberResolver for the same reason: resolveCustomerIds() below calls this
     * directly, not just a resolver method.
     *
     * @var array<int, float>|null
     */
    private ?array $churnRiskRatiosSnapshot = null;

    /**
     * Customers read per page by getChurnRiskRatiosForAllCustomers() - bounds memory by the order
     * history of this many customers instead of every non-canceled order of the whole store.
     */
    private const int CUSTOMER_PAGE_SIZE = 1000;

    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly DateTime $dateTime,
        private readonly int $customerPageSize = self::CUSTOMER_PAGE_SIZE
    ) {
    }

    /**
     * The customer's own churn-risk ratio, or null if they have fewer than 2 non-canceled
     * orders (nothing to derive a baseline interval from).
     */
    public function getChurnRiskRatioForCustomer(int $customerId): ?float
    {
        $connection = $this->resourceConnection->getConnection();
        $orderTable = $this->resourceConnection->getTableName('sales_order');

        /** @var string[] $dates */
        $dates = $connection->fetchCol(
            $connection->select()
                ->from($orderTable, 'created_at')
                ->where('customer_id = ?', $customerId)
                ->where('state != ?', 'canceled')
                ->order('created_at ASC')
        );

        return $this->ratioFromOrderDates($dates);
    }

    /**
     * Every customer with at least 2 non-canceled orders, mapped to their own churn-risk ratio —
     * the set-level counterpart Segment\SegmentMemberResolver's resolveChurnRiskAtLeast() filters
     * in PHP, same "read every customer, filter in memory" shape as
     * RfmCalculator::getAggregatesForAllCustomers()/ReorderCycleDriftCalculator::
     * getDriftRatiosForAllCustomers().
     *
     * @return array<int, float>
     */
    public function getChurnRiskRatiosForAllCustomers(): array
    {
        if ($this->churnRiskRatiosSnapshot !== null) {
            return $this->churnRiskRatiosSnapshot;
        }

        // Read one page of customers at a time (keyset on customer_id, same approach as
        // RfmCalculator::getAggregatesForAllCustomers()) instead of one fetchAll over every
        // non-canceled order of the store. A ratio only depends on one customer's own orders, so
        // computing it per page gives the same result.
        $ratios = [];
        $lastCustomerId = 0;
        do {
            $customerIds = $this->fetchCustomerPage($lastCustomerId);
            if ($customerIds === []) {
                break;
            }

            $pageLastCustomerId = (int) end($customerIds);
            foreach ($this->fetchOrderDatesByCustomer($lastCustomerId, $pageLastCustomerId) as $customerId => $dates) {
                $ratio = $this->ratioFromOrderDates($dates);
                if ($ratio !== null) {
                    $ratios[$customerId] = $ratio;
                }
            }
            $lastCustomerId = $pageLastCustomerId;
        } while (count($customerIds) === $this->customerPageSize);

        $this->churnRiskRatiosSnapshot = $ratios;

        return $ratios;
    }

    /**
     * Drops the getChurnRiskRatiosForAllCustomers() snapshot — see RfmCalculator::
     * resetSnapshotCache()'s own docblock for why this exists and who calls it.
     */
    public function resetSnapshotCache(): void
    {
        $this->churnRiskRatiosSnapshot = null;
    }

    /**
     * The next page of registered customers with at least one non-canceled order, by ascending
     * customer_id.
     *
     * @return array<int, int|string>
     */
    private function fetchCustomerPage(int $afterCustomerId): array
    {
        $connection = $this->resourceConnection->getConnection();

        /** @var array<int, int|string> $customerIds */
        $customerIds = $connection->fetchCol(
            $connection->select()
                ->distinct()
                ->from($this->resourceConnection->getTableName('sales_order'), ['customer_id'])
                // Keyset cursor: also subsumes customer_id IS NOT NULL (NULL > n is never true).
                ->where('customer_id > ?', $afterCustomerId)
                ->where('state != ?', 'canceled')
                ->order('customer_id ASC')
                ->limit($this->customerPageSize)
        );

        return $customerIds;
    }

    /**
     * Non-canceled order dates, ascending, per customer in (afterCustomerId, upToCustomerId] -
     * exactly the customers fetchCustomerPage() just returned.
     *
     * @return array<int, string[]>
     */
    private function fetchOrderDatesByCustomer(int $afterCustomerId, int $upToCustomerId): array
    {
        $connection = $this->resourceConnection->getConnection();

        /** @var array<int, array{customer_id: int|string, created_at: string}> $rows */
        $rows = $connection->fetchAll(
            $connection->select()
                ->from($this->resourceConnection->getTableName('sales_order'), ['customer_id', 'created_at'])
                ->where('customer_id > ?', $afterCustomerId)
                ->where('customer_id <= ?', $upToCustomerId)
                ->where('state != ?', 'canceled')
                ->order(['customer_id ASC', 'created_at ASC'])
        );

        $datesByCustomer = [];
        foreach ($rows as $row) {
            $datesByCustomer[(int) $row['customer_id']][] = $row['created_at'];
        }

        return $datesByCustomer;
    }

    /**
     * @param string[] $dates ascending order, one per non-canceled order
     */
    private function ratioFromOrderDates(array $dates): ?float
    {
        $count = count($dates);
        if ($count < 2) {
            return null;
        }

        // Median interval, same outlier-resistance reasoning as
        // Cron\CalculateReorderCycle's own median-over-mean choice: a single anomalous gap
        // (a long pause, or a burst of back-to-back orders) shouldn't skew the whole baseline.
        $intervals = [];
        for ($i = 1; $i < $count; $i++) {
            $intervals[] = (strtotime($dates[$i]) - strtotime($dates[$i - 1])) / 86400;
        }
        sort($intervals);

        $middle = intdiv(count($intervals), 2);
        $medianInterval = count($intervals) % 2 === 0
            ? ($intervals[$middle - 1] + $intervals[$middle]) / 2
            : $intervals[$middle];

        if ($medianInterval < 1.0) {
            // Same-day-repeat-dominated history has no meaningful cadence to drift from.
            return null;
        }

        $elapsedDays = ($this->dateTime->gmtTimestamp() - strtotime(end($dates))) / 86400;

        return max(0.0, $elapsedDays) / $medianInterval;
    }
}
