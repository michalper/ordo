<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\ReorderCycle;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Stdlib\DateTime\DateTime;

/**
 * "Drift ratio" for a reorder cycle: days elapsed since the customer's last order in that SKU,
 * divided by their own historically detected average interval (Cron\CalculateReorderCycle's
 * median, despite the column's "avg_interval_days" name). 1.0 means exactly on schedule, due
 * today; below 1.0 means still within their normal cadence; above 1.0 means already running
 * later than their own pattern predicts. A customer can have more than one (customer_id, sku)
 * cycle — the worst (highest) ratio across all of them drives both the "reorder cycle at risk"
 * segment condition and the sales-rep digest tag, since one drifting SKU is enough to flag the
 * relationship as worth a rep's attention, same reasoning as CreditLimitCalculator using the
 * single worst-case number rather than an average.
 */
class ReorderCycleDriftCalculator
{
    /**
     * Per-process snapshot cache for getDriftRatiosForAllCustomers(), reset only via
     * resetSnapshotCache() - same reasoning and lifecycle as RfmCalculator's own
     * $aggregatesSnapshot, driven by Segment\SegmentMemberResolver for the same reason: this
     * method is now also called directly by Campaign\Condition\ReorderCycleAtRisk's
     * resolveCustomerIds(), not just by SegmentMemberResolver itself.
     *
     * @var array<int, float>|null
     */
    private ?array $driftRatiosSnapshot = null;

    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly DateTime $dateTime
    ) {
    }

    /**
     * The customer's single worst (highest) drift ratio across all of their own reorder cycles,
     * or null if they have none yet (Cron\CalculateReorderCycle hasn't detected a pattern for
     * them — same "no data to compare against" fail-closed reasoning as
     * RfmCalculator::getRecencyDays()).
     */
    public function getDriftRatioForCustomer(int $customerId): ?float
    {
        $connection = $this->resourceConnection->getConnection();
        $table = $this->resourceConnection->getTableName('ordo_reorder_cycle');

        /** @var array<int, array{avg_interval_days: int|string, last_order_date: string}> $rows */
        $rows = $connection->fetchAll(
            $connection->select()
                ->from($table, ['avg_interval_days', 'last_order_date'])
                ->where('customer_id = ?', $customerId)
        );

        return $this->worstRatio($rows);
    }

    /**
     * Every customer with at least one reorder cycle row, mapped to their own worst drift ratio —
     * the set-level counterpart Segment\SegmentMemberResolver's resolveReorderCycleAtRisk()
     * filters in PHP. The database picks each customer's worst ratio, so one number per customer
     * comes back instead of every reorder cycle in the store. Same formula as worstRatio().
     *
     * @return array<int, float>
     */
    public function getDriftRatiosForAllCustomers(): array
    {
        if ($this->driftRatiosSnapshot !== null) {
            return $this->driftRatiosSnapshot;
        }

        $connection = $this->resourceConnection->getConnection();
        $table = $this->resourceConnection->getTableName('ordo_reorder_cycle');

        $worstRatio = sprintf(
            'MAX(GREATEST(%d - UNIX_TIMESTAMP(last_order_date), 0) / 86400 / avg_interval_days)',
            $this->dateTime->gmtTimestamp()
        );
        /** @var array<int, string> $rows */
        $rows = $connection->fetchPairs(
            $connection->select()
                ->from($table, ['customer_id', 'ratio' => new \Zend_Db_Expr($worstRatio)])
                ->where('avg_interval_days >= ?', 1)
                ->group('customer_id')
        );
        $ratios = array_map('floatval', $rows);

        $this->driftRatiosSnapshot = $ratios;

        return $ratios;
    }

    /**
     * Customers with a cycle that has reached the ratio, but whose expected order isn't overdue by
     * more than $maxAgeDays (0 = no limit). Past that the customer isn't late with this product any
     * more, they have stopped buying it.
     *
     * @return int[]
     */
    public function getAtRiskCustomerIds(float $minRatio, int $maxAgeDays): array
    {
        $now = $this->dateTime->gmtTimestamp();
        $connection = $this->resourceConnection->getConnection();
        $select = $connection->select()
            ->distinct()
            ->from($this->resourceConnection->getTableName('ordo_reorder_cycle'), ['customer_id'])
            ->where('avg_interval_days >= ?', 1)
            ->where(
                sprintf('GREATEST(%d - UNIX_TIMESTAMP(last_order_date), 0) / 86400 / avg_interval_days >= ?', $now),
                (string) $minRatio
            );
        if ($maxAgeDays > 0) {
            $select->where('next_expected_date >= ?', gmdate('Y-m-d', $now - $maxAgeDays * 86400));
        }

        /** @var string[] $customerIds */
        $customerIds = $connection->fetchCol($select);

        return array_map(static fn (string $customerId): int => (int) $customerId, $customerIds);
    }

    /**
     * Drops the getDriftRatiosForAllCustomers() snapshot - see RfmCalculator::
     * resetSnapshotCache()'s own docblock for why this exists and who calls it.
     */
    public function resetSnapshotCache(): void
    {
        $this->driftRatiosSnapshot = null;
    }

    /**
     * @param array<int, array{avg_interval_days: int|string, last_order_date: string}> $rows
     */
    private function worstRatio(array $rows): ?float
    {
        $worst = null;

        foreach ($rows as $row) {
            $avgIntervalDays = (int) $row['avg_interval_days'];
            if ($avgIntervalDays < 1) {
                continue;
            }

            $elapsedDays = ($this->dateTime->gmtTimestamp() - strtotime((string) $row['last_order_date'])) / 86400;
            $ratio = max(0.0, $elapsedDays) / $avgIntervalDays;

            if ($worst === null || $ratio > $worst) {
                $worst = $ratio;
            }
        }

        return $worst;
    }
}
