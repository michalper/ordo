<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Clv;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Ordo\Automation\Helper\Config;

/**
 * Customer Lifetime Value — the forward-looking counterpart to RfmCalculator: RFM ranks
 * customers by what they've already done, this projects what a customer is likely worth going
 * forward. Same "derive it from sales_order every time, no separate ledger" approach as
 * RfmCalculator/Model\CreditLimitCalculator; the same non-canceled-order filter is reused so a
 * customer's CLV inputs never disagree with their RFM inputs over which orders count.
 *
 * Model chosen deliberately over anything ML-based: this is a marketing-automation module, not
 * a data-science platform, and a full predictive model (e.g. BG/NBD, gamma-gamma) would need a
 * training pipeline, a lot more historical data than many stores running this module actually
 * have, and would be effectively unauditable to a merchant reading the admin UI. Instead this
 * uses the standard, explainable "textbook" CLV formula:
 *
 *   CLV = average order value  x  purchase frequency (orders/year)  x  projection window (years)
 *
 * - Average order value = monetary total / order count, identical inputs to RfmCalculator's own
 *   getMonetaryTotal()/getFrequency() - including base_grand_total, not grand_total, for the
 *   same reason RfmCalculator itself uses it: a customer with orders placed under more than one
 *   currency would otherwise have unrelated currencies summed into one meaningless number.
 * - Purchase frequency is annualized from the customer's own tenure (time since their first
 *   non-canceled order) rather than a fixed global window, so a customer who ordered 4 times in
 *   2 months projects a much higher run rate than one who ordered 4 times in 4 years. Tenure is
 *   floored at getClvMinTenureMonths() (admin-configurable) so a brand-new customer's very first
 *   order doesn't get annualized into an absurd, near-infinite run rate from a near-zero tenure
 *   denominator.
 * - The projection window (getClvProjectionYears(), admin-configurable) is how many years of
 *   that run rate to project forward — the "lifespan estimate" of the classic AOV x frequency x
 *   lifespan formula, made a tunable instead of a guessed constant since it varies a lot by
 *   vertical (B2B accounts commonly retained for years vs. B2C impulse categories).
 *
 * This is intentionally simple and auditable over statistically fancier: an admin can explain
 * "why is this customer's CLV 4500 PLN" in one sentence, which a black-box model can't offer.
 */
class ClvCalculator
{
    /**
     * Same rationale as RfmCalculator::PERCENTILE_CACHE_TTL_SECONDS - fresh enough that a burst
     * of campaign/condition checks against the same trigger event share one computation, short
     * enough that a long-lived queue consumer never serves data more than this many seconds
     * stale.
     *
     * @var array<int, float>|null
     */
    private ?array $clvScoreCache = null;

    private ?int $clvScoreCachedAt = null;

    private const int CLV_CACHE_TTL_SECONDS = 60;

    /**
     * Same rationale as RfmCalculator::SCAN_PAGE_SIZE - bounds the SQL round-trip size for the
     * whole-customer-base scan, not the final in-memory array (which a whole-base ranking
     * inherently needs regardless).
     */
    private const int SCAN_PAGE_SIZE = 5000;

    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly DateTime $dateTime,
        private readonly Config $config
    ) {
    }

    private function tenureYearsFromFirstOrderAt(string $firstOrderAt): float
    {
        $days = ($this->dateTime->gmtTimestamp() - strtotime($firstOrderAt)) / 86400;
        $minTenureYears = $this->config->getClvMinTenureMonths() / 12;

        return max($minTenureYears, $days / 365);
    }

    /**
     * Live projected CLV for one customer: average order value x annualized purchase frequency
     * x the configured projection window. 0.0 for a customer with no non-canceled orders — a
     * prospect with zero purchase history has no historical basis to project from, same
     * "zero-order customer is the floor, not an unknown" convention as
     * RfmCalculator::computePercentileRanks().
     */
    public function getProjectedClv(int $customerId): float
    {
        $connection = $this->resourceConnection->getConnection();
        $orderTable = $this->resourceConnection->getTableName('sales_order');

        $row = $connection->fetchRow(
            $connection->select()
                ->from($orderTable, [
                    'frequency' => 'COUNT(*)',
                    'monetary' => 'SUM(base_grand_total)',
                    'first_order_at' => 'MIN(created_at)',
                ])
                ->where('customer_id = ?', $customerId)
                ->where('state != ?', 'canceled')
        );
        /** @var array<string, mixed> $row */

        $frequency = (int) ($row['frequency'] ?? 0);
        if ($frequency === 0 || !($row['first_order_at'] ?? null)) {
            return 0.0;
        }

        return $this->projectClv($frequency, (float) $row['monetary'], (string) $row['first_order_at']);
    }

    /**
     * The one CLV formula (class docblock): average order value x annualized purchase
     * frequency x the configured projection window — shared by the single-customer and
     * whole-base paths so the two can never drift apart.
     */
    private function projectClv(int $frequency, float $monetary, string $firstOrderAt): float
    {
        $averageOrderValue = $monetary / $frequency;
        $annualFrequency = $frequency / $this->tenureYearsFromFirstOrderAt($firstOrderAt);

        return $averageOrderValue * $annualFrequency * $this->config->getClvProjectionYears();
    }

    /**
     * Projected CLV for every customer with at least one non-canceled order, in a single grouped
     * query — the set-level counterpart to getProjectedClv(), the same "one query instead of one
     * per customer" tradeoff as RfmCalculator::getAggregatesForAllCustomers().
     *
     * @return array<int, float>
     */
    public function computeClvForAllCustomers(): array
    {
        $connection = $this->resourceConnection->getConnection();
        $orderTable = $this->resourceConnection->getTableName('sales_order');

        $scores = [];
        $offset = 0;

        do {
            $rows = $connection->fetchAll(
                $connection->select()
                    ->from($orderTable, [
                        'customer_id' => 'customer_id',
                        'frequency' => 'COUNT(*)',
                        'monetary' => 'SUM(base_grand_total)',
                        'first_order_at' => 'MIN(created_at)',
                    ])
                    ->where('state != ?', 'canceled')
                    ->where('customer_id IS NOT NULL')
                    ->group('customer_id')
                    ->order('customer_id ASC')
                    ->limit(self::SCAN_PAGE_SIZE, $offset)
            );

            /** @var array<string, mixed> $row */
            foreach ($rows as $row) {
                // frequency (COUNT(*) per group) is always >= 1 and first_order_at
                // (MIN(created_at), a NOT NULL column) always set here — no zero-guard needed,
                // unlike getProjectedClv()'s single-customer query, which CAN come back empty.
                $scores[(int) $row['customer_id']] = $this->projectClv(
                    (int) $row['frequency'],
                    (float) $row['monetary'],
                    (string) $row['first_order_at']
                );
            }

            $offset += self::SCAN_PAGE_SIZE;
        } while (count($rows) === self::SCAN_PAGE_SIZE);

        return $scores;
    }

    /**
     * Time-bounded-cached CLV scores, read from Cron\RecomputeClvScores's precomputed table when
     * populated and falling back to a live compute otherwise — same shape as
     * RfmCalculator::getPercentileRanks().
     *
     * @return array<int, float>
     */
    public function getClvScores(): array
    {
        $now = $this->dateTime->gmtTimestamp();

        if ($this->clvScoreCache !== null
            && $this->clvScoreCachedAt !== null
            && ($now - $this->clvScoreCachedAt) < self::CLV_CACHE_TTL_SECONDS
        ) {
            return $this->clvScoreCache;
        }

        $scores = $this->readStoredClvScores() ?? $this->computeClvForAllCustomers();

        $this->clvScoreCache = $scores;
        $this->clvScoreCachedAt = $now;

        return $scores;
    }

    /**
     * @return array<int, float>|null null when the table has never been populated yet, so
     *   getClvScores() can fall back to computing live rather than treating "no cron run yet" as
     *   "no customers exist" (identical convention to RfmCalculator::readStoredPercentileRanks()).
     */
    private function readStoredClvScores(): ?array
    {
        $connection = $this->resourceConnection->getConnection();
        $table = $this->resourceConnection->getTableName('ordo_customer_clv_score');
        $customerTable = $this->resourceConnection->getTableName('customer_entity');

        // Same stale-row concern (and the same join-based fix) as
        // RfmCalculator::readStoredPercentileRanks(): ordo_customer_clv_score has no FK to
        // customer_entity, so a customer deleted after the last recompute would otherwise still
        // match a segment condition against a stale cached score.
        $rows = $connection->fetchAll(
            $connection->select()
                ->from(['s' => $table], ['customer_id', 'clv_score'])
                ->join(['c' => $customerTable], 's.customer_id = c.entity_id', [])
        );

        if ($rows === []) {
            return null;
        }

        $scores = [];
        /** @var array<string, mixed> $row */
        foreach ($rows as $row) {
            $scores[(int) $row['customer_id']] = (float) $row['clv_score'];
        }

        return $scores;
    }

    /**
     * Computes fresh CLV projections for every customer with order history and replaces
     * ordo_customer_clv_score wholesale — called by Cron\RecomputeClvScores, never on the
     * campaign-dispatch/segment-resolve hot path. Full replace rather than a per-row diff for the
     * same reason as RfmCalculator::recomputeAndStoreScores(): a projection depends only on that
     * one customer's own order history, but keeping the write path structurally identical to RFM
     * keeps both crons easy to reason about together.
     */
    public function recomputeAndStoreScores(): void
    {
        $scores = $this->computeClvForAllCustomers();

        $connection = $this->resourceConnection->getConnection();
        $table = $this->resourceConnection->getTableName('ordo_customer_clv_score');

        $rows = [];
        foreach ($scores as $customerId => $score) {
            $rows[] = [
                'customer_id' => $customerId,
                'clv_score' => $score,
            ];
        }

        // One transaction, as in RfmCalculator::recomputeAndStoreScores(): readers never see the
        // table empty or half refilled between the delete and the inserts (the dashboard would
        // show no average and segment conditions would fall back to a slow live compute), and a
        // failure mid-run keeps the previous scores instead of leaving the table partly empty.
        $connection->beginTransaction();
        try {
            $connection->delete($table);
            foreach (array_chunk($rows, 500) as $chunk) {
                $connection->insertMultiple($table, $chunk);
            }
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }
    }

    /**
     * Drops the precomputed rows for the given customers from ordo_customer_clv_score — same
     * "no stored primary entity to mass-delete" rationale as
     * RfmCalculator::resetScoresForCustomers().
     *
     * @param int[] $customerIds
     */
    public function resetScoresForCustomers(array $customerIds): int
    {
        if ($customerIds === []) {
            return 0;
        }

        $connection = $this->resourceConnection->getConnection();
        $table = $this->resourceConnection->getTableName('ordo_customer_clv_score');

        return (int) $connection->delete($table, ['customer_id IN (?)' => $customerIds]);
    }

    /**
     * Average projected CLV across every customer with a stored score - the dashboard KPI's
     * aggregate number.
     *
     * Summed and counted by the database over the same rows readStoredClvScores() reads (stored
     * scores of customers that still exist) instead of loading every score into PHP first. SUM()
     * and COUNT() rather than AVG(): MySQL rounds AVG() of a DECIMAL to 8 decimal places, while
     * dividing the exact SUM() keeps the number identical to a PHP sum / count.
     *
     * Null when the table has no rows yet (Cron\RecomputeClvScores has not run since install).
     * This is read on an admin page load, so it never falls back to computing every customer's
     * CLV live - that took 20+ seconds on a store with 500k orders.
     */
    public function getAverageClvScore(): ?float
    {
        $connection = $this->resourceConnection->getConnection();
        $table = $this->resourceConnection->getTableName('ordo_customer_clv_score');
        $customerTable = $this->resourceConnection->getTableName('customer_entity');

        /** @var array{clv_sum: numeric-string|null, clv_count: numeric-string} $totals */
        $totals = $connection->fetchRow(
            $connection->select()
                ->from(['s' => $table], ['clv_sum' => 'SUM(s.clv_score)', 'clv_count' => 'COUNT(*)'])
                ->join(['c' => $customerTable], 's.customer_id = c.entity_id', [])
        );

        // clv_score is NOT NULL, so SUM() is NULL exactly when there are no rows (count 0).
        if ($totals['clv_sum'] === null) {
            return null;
        }

        return $totals['clv_sum'] / $totals['clv_count'];
    }
}
