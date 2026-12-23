<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Rfm;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;
use Magento\Framework\Stdlib\DateTime\DateTime;

/**
 * Recency/Frequency/Monetary, computed live from sales_order — same "no separate ledger,
 * derive it from order data every time" approach as Model\CreditLimitCalculator. Every non
 * canceled order counts toward frequency/monetary; "canceled" is excluded the same way
 * CreditLimitCalculator excludes it from used credit.
 */
class RfmCalculator
{
    /**
     * getPercentileRanks() is a whole-customer-base scan+sort — cheap to call once per campaign
     * dispatch, expensive if every percentile condition on every campaign recomputes it for the
     * same single-customer check within the same event. Campaign\Condition\*PercentileAtLeast
     * has no natural "start of this dispatch" hook to reset a cache against (unlike
     * SegmentMemberResolver, which resets its own cache at the top of each resolve call), so this
     * is time-bounded instead: fresh enough that a burst of campaigns/conditions checking the
     * same trigger event all hit one cached computation, short enough that a long-lived queue
     * consumer process (this module's campaign dispatch runs through one, see AGENTS.md) never
     * serves data more than this many seconds stale.
     *
     * @var array<int, array{recency_percentile: float, frequency_percentile: float, monetary_percentile: float}>|null
     */
    private ?array $percentileRanksCache = null;

    private ?int $percentileRanksCachedAt = null;

    /**
     * What a customer spent: order totals less the refunded part, in the base currency
     * (docs/adr/0157). base_total_refunded is NULL on an order that was never refunded.
     */
    public const string SPEND_SQL = 'SUM(base_grand_total - COALESCE(base_total_refunded, 0))';

    private const int PERCENTILE_CACHE_TTL_SECONDS = 60;

    /**
     * Per-process snapshot cache for getAggregatesForAllCustomers()/getAllCustomerIds(), reset
     * only via resetSnapshotCache() - previously this caching lived one layer up, duplicated in
     * Segment\SegmentMemberResolver's own $aggregatesCache, which only helped when
     * SegmentMemberResolver itself called getAggregatesForAllCustomers(). Once the RFM segment
     * conditions (Campaign\Condition\RecencyDaysAtMost/OrderFrequencyAtLeast/MonetaryTotalAtLeast)
     * became independently resolvable via ConditionPool instead of being hardcoded resolver
     * methods on SegmentMemberResolver, they call this method directly too - the cache has to
     * live here to still be shared across every condition in one segment resolve, or across every
     * segment in one SegmentMemberResolver::beginBatch()/endBatch() batch (which now calls
     * resetSnapshotCache() instead of managing the snapshot itself).
     *
     * @var array<int, array{frequency: int, monetary: float, recency_days: int|null, last_order_at: string|null}>|null
     */
    private ?array $aggregatesSnapshot = null;

    /**
     * @var int[]|null
     */
    private ?array $allCustomerIdsSnapshot = null;

    /**
     * Bounds how many rows getAllCustomerIds()/getAggregatesForAllCustomers() pull into PHP per
     * round trip — without this, both ran a single unbounded SELECT over the whole customer_entity
     * / sales_order tables, exactly the "unbounded full-table scan" ROADMAP.md Tier 4 flags as a
     * real memory-exhaustion risk on a large store. Paginated with a keyset cursor (WHERE
     * entity_id/customer_id > last id seen + ORDER BY ... ASC + LIMIT) rather than LIMIT/OFFSET,
     * which made MySQL re-walk every earlier row/group on each page — quadratic over the whole
     * scan. Both callers (computePercentileRanks() and SegmentMemberResolver) still need the
     * complete id list / aggregate map in memory afterward to sort/rank against — pagination here
     * bounds the SQL round-trip size, not the final PHP array, which percentile ranking
     * inherently needs whole regardless.
     */
    private const int SCAN_PAGE_SIZE = 5000;

    private const int RESET_CHUNK_SIZE = 1000;

    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly DateTime $dateTime
    ) {
    }

    /**
     * Days since the customer's most recent non-canceled order, or null if they have none.
     */
    public function getRecencyDays(int $customerId): ?int
    {
        $connection = $this->resourceConnection->getConnection();
        $orderTable = $this->resourceConnection->getTableName('sales_order');

        $lastOrderAt = $connection->fetchOne(
            $connection->select()
                ->from($orderTable, 'MAX(created_at)')
                ->where('customer_id = ?', $customerId)
                ->where('state != ?', 'canceled')
        );

        return $this->recencyDaysFromOrderDate($lastOrderAt ? (string) $lastOrderAt : null);
    }

    /**
     * Shared by getRecencyDays() and getAggregatesForAllCustomers() so the two call sites can
     * never drift apart on what "days since order" means.
     */
    private function recencyDaysFromOrderDate(?string $lastOrderAt): ?int
    {
        if (!$lastOrderAt) {
            return null;
        }

        $days = ($this->dateTime->gmtTimestamp() - strtotime($lastOrderAt)) / 86400;

        return max(0, (int) floor($days));
    }

    /**
     * Count of the customer's non-canceled orders.
     */
    public function getFrequency(int $customerId): int
    {
        $connection = $this->resourceConnection->getConnection();
        $orderTable = $this->resourceConnection->getTableName('sales_order');

        $count = $connection->fetchOne(
            $connection->select()
                ->from($orderTable, 'COUNT(*)')
                ->where('customer_id = ?', $customerId)
                ->where('state != ?', 'canceled')
        );

        return (int) $count;
    }

    /**
     * Sum of the customer's non-canceled orders less refunds — base currency, not
     * order currency, same reasoning as CreditLimitCalculator's own base_total_due choice: a
     * customer with orders placed under more than one currency (multi-store/website-currency
     * install) would otherwise have unrelated currencies summed into one meaningless number.
     */
    public function getMonetaryTotal(int $customerId): float
    {
        $connection = $this->resourceConnection->getConnection();
        $orderTable = $this->resourceConnection->getTableName('sales_order');

        $total = $connection->fetchOne(
            $connection->select()
                ->from($orderTable, self::SPEND_SQL)
                ->where('customer_id = ?', $customerId)
                ->where('state != ?', 'canceled')
        );

        return (float) $total;
    }

    /**
     * Frequency/monetary/recency for every customer with at least one non-canceled order, in a
     * single grouped query — the aggregate that SegmentMemberResolver's RFM conditions filter in
     * PHP against, instead of running getRecencyDays()/getFrequency()/getMonetaryTotal() once per
     * customer. Recency math is identical to getRecencyDays() so results never drift between the
     * single-customer and set-level paths.
     *
     * @return array<int, array{frequency: int, monetary: float, recency_days: int|null, last_order_at: string|null}>
     */
    public function getAggregatesForAllCustomers(): array
    {
        if ($this->aggregatesSnapshot !== null) {
            return $this->aggregatesSnapshot;
        }

        $connection = $this->resourceConnection->getConnection();
        $orderTable = $this->resourceConnection->getTableName('sales_order');

        $aggregates = [];
        $lastCustomerId = 0;

        do {
            $rows = $connection->fetchAll(
                $connection->select()
                    ->from($orderTable, [
                        'customer_id' => 'customer_id',
                        'frequency' => 'COUNT(*)',
                        'monetary' => self::SPEND_SQL,
                        'last_order_at' => 'MAX(created_at)',
                    ])
                    ->where('state != ?', 'canceled')
                    // Keyset cursor on the GROUP BY key itself: filtering customer_id before
                    // grouping excludes exactly the already-returned groups (also subsumes the
                    // old customer_id IS NOT NULL — NULL > n is never true).
                    ->where('customer_id > ?', $lastCustomerId)
                    ->group('customer_id')
                    ->order('customer_id ASC')
                    ->limit(self::SCAN_PAGE_SIZE)
            );

            /** @var array<string, mixed> $row */
            foreach ($rows as $row) {
                $customerId = (int) $row['customer_id'];
                $lastCustomerId = $customerId;
                $lastOrderAt = $row['last_order_at'] ?? null;

                $lastOrderAt = $lastOrderAt ? (string) $lastOrderAt : null;

                $aggregates[$customerId] = [
                    'frequency' => (int) $row['frequency'],
                    'monetary' => (float) $row['monetary'],
                    'recency_days' => $this->recencyDaysFromOrderDate($lastOrderAt),
                    'last_order_at' => $lastOrderAt,
                ];
            }
        } while (count($rows) === self::SCAN_PAGE_SIZE);

        $this->aggregatesSnapshot = $aggregates;

        return $aggregates;
    }

    /**
     * Percentile rank (0-100) per customer on each of the three RFM metrics, over the WHOLE
     * customer base — every row in customer_entity, not just customers who have ordered. This is
     * the relative counterpart to getAggregatesForAllCustomers()'s absolute numbers: a segment
     * condition can ask for "top 20% by spend" instead of having to know that the store's top
     * 20% happens to start at 4,300 PLN.
     *
     * Definition, for a customer c out of N total customers:
     *  - monetary/frequency (higher raw value = better):
     *      percentile(c) = count(customers with metric <= metric(c)) / N * 100
     *  - recency (LOWER days since last order = better):
     *      percentile(c) = count(customers with days >= days(c)) / N * 100,
     *    where a customer with no orders at all has "days since last order" = infinity.
     * So percentile 100 is always the best end of the metric, and a zero-order customer lands at
     * or near percentile 0 on all three.
     *
     * Computed in PHP from the two existing queries (getAggregatesForAllCustomers() +
     * getAllCustomerIds()) rather than a third raw-SQL window-function query: it costs no extra
     * round trip, keeps the recency day-math byte-identical to getRecencyDays(), and the sorting
     * is O(N log N) over customer IDs, which is the same order of data the resolver already
     * holds in memory anyway.
     *
     * @return array<int, array{recency_percentile: float, frequency_percentile: float, monetary_percentile: float}>
     */
    public function getPercentileRanks(): array
    {
        $now = $this->dateTime->gmtTimestamp();

        if ($this->percentileRanksCache !== null
            && $this->percentileRanksCachedAt !== null
            && ($now - $this->percentileRanksCachedAt) < self::PERCENTILE_CACHE_TTL_SECONDS
        ) {
            return $this->percentileRanksCache;
        }

        // A genuine recompute (TTL expired) must see genuinely fresh aggregates/customer-ids too
        // - otherwise computePercentileRanks() below would silently reuse whatever
        // getAggregatesForAllCustomers()/getAllCustomerIds() last cached, defeating the TTL this
        // method exists to enforce for its own long-lived-process callers (see this method's own
        // class-level docblock). Segment\SegmentMemberResolver's own batch window is unaffected
        // in the common case - a batch shorter than the TTL never reaches this branch at all.
        $this->resetSnapshotCache();

        $ranks = $this->readStoredPercentileRanks() ?? $this->computePercentileRanks();

        $this->percentileRanksCache = $ranks;
        $this->percentileRanksCachedAt = $now;

        return $ranks;
    }

    /**
     * Reads Cron\RecomputeRfmScores's precomputed table instead of scanning/sorting the whole
     * customer base — this is what "scheduled recomputation" actually buys: a campaign dispatch
     * or segment resolve becomes one indexed-ish SELECT instead of an O(N log N) sort, at the
     * cost of percentiles being as fresh as the last cron run rather than the current instant.
     * Returns null (not []) when the table has never been populated yet, so getPercentileRanks()
     * can fall back to computing live instead of treating "no cron has run yet" as "no
     * customers exist".
     *
     * @return array<int, array{
     *     recency_percentile: float,
     *     frequency_percentile: float,
     *     monetary_percentile: float
     * }>|null
     */
    private function readStoredPercentileRanks(): ?array
    {
        $rows = $this->resourceConnection->getConnection()->fetchAll($this->storedRanksSelect());

        if ($rows === []) {
            return null;
        }

        $ranks = [];
        /** @var array<string, mixed> $row */
        foreach ($rows as $row) {
            $ranks[(int) $row['customer_id']] = $this->storedRowToRanks($row);
        }

        return $ranks;
    }

    /**
     * One customer's percentile ranks from Cron\RecomputeRfmScores's precomputed table, or null
     * when they have no stored row - one indexed lookup instead of reading every stored row into
     * PHP for a single-customer check (a percentile campaign/segment condition, the Customer 360
     * RFM label).
     *
     * Also null when the table has no rows at all (the cron has not run since install). This
     * path runs inside requests (Customer 360, cart price rules, GraphQL, personalised content),
     * so it never falls back to ranking the whole customer base live the way the set-level
     * getPercentileRanks() does for crons and queue consumers.
     *
     * @return array{recency_percentile: float, frequency_percentile: float, monetary_percentile: float}|null
     */
    public function getPercentileRanksForCustomer(int $customerId): ?array
    {
        $connection = $this->resourceConnection->getConnection();

        /** @var array<string, mixed>|false $row */
        $row = $connection->fetchRow($this->storedRanksSelect()->where('s.customer_id = ?', $customerId));

        return $row ? $this->storedRowToRanks($row) : null;
    }

    /**
     * The stored-table read shared by readStoredPercentileRanks() and
     * getPercentileRanksForCustomer(), so "the table is populated" means the same thing on both.
     */
    private function storedRanksSelect(): Select
    {
        $connection = $this->resourceConnection->getConnection();
        $table = $this->resourceConnection->getTableName('ordo_customer_rfm_score');
        $customerTable = $this->resourceConnection->getTableName('customer_entity');

        // ordo_customer_rfm_score has no FK to customer_entity (same small-table, JOIN-mitigated
        // design as CustomerScoreManager/CustomerTagManager - see those classes' own docblocks),
        // so a customer deleted after Cron\RecomputeRfmScores last ran would otherwise still have
        // a stale row here. Unlike those two, this table's rows are read directly as the matching
        // set for a percentile segment condition (Segment\SegmentMemberResolver::
        // resolvePercentileAtLeast()), not just looked up by an already-known id - a deleted
        // customer's stale row would incorrectly count as a segment match until the next
        // recompute. Found via a code audit: the live computation path (computePercentileRanks())
        // already derives its customer universe from customer_entity via getAllCustomerIds(), so
        // this join just makes the cached/stored path consistent with it.
        return $connection->select()
            ->from(['s' => $table], [
                'customer_id',
                'recency_percentile',
                'frequency_percentile',
                'monetary_percentile',
            ])
            ->join(['c' => $customerTable], 's.customer_id = c.entity_id', []);
    }

    /**
     * @param array<string, mixed> $row
     * @return array{recency_percentile: float, frequency_percentile: float, monetary_percentile: float}
     */
    private function storedRowToRanks(array $row): array
    {
        return [
            'recency_percentile' => (float) $row['recency_percentile'],
            'frequency_percentile' => (float) $row['frequency_percentile'],
            'monetary_percentile' => (float) $row['monetary_percentile'],
        ];
    }

    /**
     * Computes fresh percentile ranks and 1-5 quintile buckets for every customer and replaces
     * ordo_customer_rfm_score wholesale — called by Cron\RecomputeRfmScores, never on the
     * campaign-dispatch/segment-resolve hot path. A full replace (not an upsert-per-row diff)
     * because quintile boundaries shift as the customer base changes, so last run's row for a
     * customer who didn't change can still need a new quintile if enough OTHER customers did.
     */
    public function recomputeAndStoreScores(): void
    {
        $ranks = $this->computePercentileRanks();
        // Same snapshot computePercentileRanks() just ranked, so the stored raw metrics and the
        // stored quintiles always describe the same moment.
        $aggregates = $this->getAggregatesForAllCustomers();

        $connection = $this->resourceConnection->getConnection();
        $table = $this->resourceConnection->getTableName('ordo_customer_rfm_score');

        $rows = [];
        foreach ($ranks as $customerId => $rank) {
            $aggregate = $aggregates[$customerId] ?? null;
            $rows[] = [
                'customer_id' => $customerId,
                'recency_percentile' => $rank['recency_percentile'],
                'frequency_percentile' => $rank['frequency_percentile'],
                'monetary_percentile' => $rank['monetary_percentile'],
                'recency_quintile' => $this->quintileFromPercentile($rank['recency_percentile']),
                'frequency_quintile' => $this->quintileFromPercentile($rank['frequency_percentile']),
                'monetary_quintile' => $this->quintileFromPercentile($rank['monetary_percentile']),
                // The raw metrics the RFM report grid shows next to the quintiles - stored so the
                // grid never aggregates the whole order history inside an admin request.
                'frequency' => $aggregate['frequency'] ?? 0,
                'monetary' => $aggregate['monetary'] ?? 0.0,
                'last_order_at' => $aggregate['last_order_at'] ?? null,
            ];
        }

        // Wrapped in one transaction so a crash mid-run can't leave the table empty (or
        // partially repopulated) between the delete and the inserts - getPercentileRanks()'s own
        // live-compute fallback already makes a stale table merely slow, not wrong, but there's
        // no reason to open that window at all when it costs nothing to avoid.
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
     * When Cron\RecomputeRfmScores last wrote ordo_customer_rfm_score (its newest row), or null
     * when the table is empty - the RFM report shows this as "scores as of", or that the scores
     * have not been calculated yet.
     */
    public function getScoresComputedAt(): ?string
    {
        $connection = $this->resourceConnection->getConnection();
        // MAX() over an empty table is NULL - fetchOne() gives null, and (string) makes that ''.
        $computedAt = (string) $connection->fetchOne(
            $connection->select()->from(
                $this->resourceConnection->getTableName('ordo_customer_rfm_score'),
                [new \Zend_Db_Expr('MAX(computed_at)')]
            )
        );

        return $computedAt !== '' ? $computedAt : null;
    }

    /**
     * Drops the precomputed rows for the given customers from ordo_customer_rfm_score —
     * Controller\Adminhtml\Rfm\MassDelete's "mass action" for a grid whose own rows (a customer
     * plus their stored scores, see Model\ResourceModel\Rfm\Grid\Collection's docblock) have no
     * stored primary entity to delete. Deleting the cached row for a customer is this
     * grid's real equivalent of a mass-delete: getPercentileRanks() falls back to computing that
     * customer live (same as before Cron\RecomputeRfmScores first ran), and the next scheduled
     * recompute repopulates it — nothing that was actually storing state gets removed.
     *
     * @param int[] $customerIds
     */
    public function resetScoresForCustomers(array $customerIds): int
    {
        $connection = $this->resourceConnection->getConnection();
        $table = $this->resourceConnection->getTableName('ordo_customer_rfm_score');

        $deleted = 0;
        foreach (array_chunk($customerIds, self::RESET_CHUNK_SIZE) as $chunk) {
            $deleted += $connection->delete($table, ['customer_id IN (?)' => $chunk]);
        }

        return $deleted;
    }

    /**
     * "555" (best on all three) down to "111" (worst) — the standard RFM-notation score, read
     * from the same precomputed table getPercentileRanks() falls back to live computation for.
     * Returns null for a customer with no stored row - e.g. Cron\RecomputeRfmScores hasn't run
     * yet, or the customer registered after its last run.
     */
    public function getRfmScoreLabel(int $customerId): ?string
    {
        $rank = $this->getPercentileRanksForCustomer($customerId);
        if ($rank === null) {
            return null;
        }

        return sprintf(
            '%d%d%d',
            $this->quintileFromPercentile($rank['recency_percentile']),
            $this->quintileFromPercentile($rank['frequency_percentile']),
            $this->quintileFromPercentile($rank['monetary_percentile'])
        );
    }

    /**
     * Percentile 0-100 (100 = best) -> quintile 1-5 (5 = best): (0, 20] -> 1, ..., (80, 100] -> 5,
     * with 0 itself clamped up to quintile 1 rather than 0 (there's no "quintile 0").
     */
    private function quintileFromPercentile(float $percentile): int
    {
        return max(1, min(5, (int) ceil($percentile / 20)));
    }

    /**
     * @return array<int, array{recency_percentile: float, frequency_percentile: float, monetary_percentile: float}>
     */
    private function computePercentileRanks(): array
    {
        $customerIds = $this->getAllCustomerIds();
        $total = count($customerIds);

        if ($total === 0) {
            return [];
        }

        $aggregates = $this->getAggregatesForAllCustomers();

        $frequencies = [];
        $monetaries = [];
        $recencies = [];

        foreach ($customerIds as $customerId) {
            $aggregate = $aggregates[$customerId] ?? null;
            $frequencies[$customerId] = (float) ($aggregate['frequency'] ?? 0);
            $monetaries[$customerId] = (float) ($aggregate['monetary'] ?? 0.0);
            // No orders (or an aggregate row with no usable last_order_at) means "infinitely
            // stale", which is the worst possible recency — INF compares correctly against every
            // real day count, so it needs no special-casing below.
            $recencies[$customerId] = $aggregate === null || $aggregate['recency_days'] === null
                ? INF
                : (float) $aggregate['recency_days'];
        }

        // Only customers with at least one non-canceled order (aggregates has a row for them)
        // are ranked by the count-based formulas below - a zero-order customer is always
        // percentile 0 by definition, not computed from where they'd land among the count-based
        // formula's own ties. That formula degenerates on a dataset where every customer (or
        // every customer minus this one) has an identical value: a single zero-order customer in
        // a single-customer store, or a store where literally no one has ordered yet, would
        // otherwise count as "<= me"/">= me" against itself and land at percentile 100 - the
        // exact opposite of the "never a top spender with zero orders" guarantee this method's
        // own docblock promises. Bypassing the formula entirely for zero-order customers is
        // correct regardless of how the rest of the customer base is distributed.
        $sortedFrequencies = array_values($frequencies);
        $sortedMonetaries = array_values($monetaries);
        $sortedRecencies = array_values($recencies);
        sort($sortedFrequencies);
        sort($sortedMonetaries);
        sort($sortedRecencies);

        $ranks = [];
        foreach ($customerIds as $customerId) {
            $hasOrders = isset($aggregates[$customerId]);

            $ranks[$customerId] = [
                'recency_percentile' => $hasOrders
                    ? $this->countAtLeast($sortedRecencies, $recencies[$customerId]) / $total * 100.0
                    : 0.0,
                'frequency_percentile' => $hasOrders
                    ? $this->countAtMost($sortedFrequencies, $frequencies[$customerId]) / $total * 100.0
                    : 0.0,
                'monetary_percentile' => $hasOrders
                    ? $this->countAtMost($sortedMonetaries, $monetaries[$customerId]) / $total * 100.0
                    : 0.0,
            ];
        }

        return $ranks;
    }

    /**
     * How many entries of an ascending-sorted list are <= $value (binary upper bound).
     *
     * @param float[] $sortedValues ascending
     */
    private function countAtMost(array $sortedValues, float $value): int
    {
        $low = 0;
        $high = count($sortedValues);

        while ($low < $high) {
            $mid = intdiv($low + $high, 2);
            if ($sortedValues[$mid] <= $value) {
                $low = $mid + 1;
            } else {
                $high = $mid;
            }
        }

        return $low;
    }

    /**
     * How many entries of an ascending-sorted list are >= $value (binary lower bound, inverted).
     *
     * @param float[] $sortedValues ascending
     */
    private function countAtLeast(array $sortedValues, float $value): int
    {
        $low = 0;
        $high = count($sortedValues);

        while ($low < $high) {
            $mid = intdiv($low + $high, 2);
            if ($sortedValues[$mid] < $value) {
                $low = $mid + 1;
            } else {
                $high = $mid;
            }
        }

        return count($sortedValues) - $low;
    }

    /**
     * Every customer ID in customer_entity, regardless of order history — used by
     * SegmentMemberResolver's order_frequency_at_least/monetary_total_at_least handling for a
     * threshold <= 0. getAggregatesForAllCustomers() only returns rows for customers with at
     * least one non-canceled order (it's a GROUP BY over sales_order), but a customer with zero
     * orders still satisfies "frequency >= 0" / "monetary >= 0" under the single-customer path
     * (RfmCalculator::getFrequency()/getMonetaryTotal() return 0/0.0 for them, and 0 >= 0 is
     * true) — so resolving a threshold <= 0 against the aggregate map alone would silently drop
     * every zero-order customer instead of matching everyone, same as it should.
     *
     * @return int[]
     */
    public function getAllCustomerIds(): array
    {
        if ($this->allCustomerIdsSnapshot !== null) {
            return $this->allCustomerIdsSnapshot;
        }

        $connection = $this->resourceConnection->getConnection();
        $customerTable = $this->resourceConnection->getTableName('customer_entity');

        $ids = [];
        $lastId = 0;

        do {
            $page = $connection->fetchCol(
                $connection->select()
                    ->from($customerTable, 'entity_id')
                    // Keyset cursor, same shape as getAggregatesForAllCustomers() — see
                    // SCAN_PAGE_SIZE's doc for why not LIMIT/OFFSET.
                    ->where('entity_id > ?', $lastId)
                    ->order('entity_id ASC')
                    ->limit(self::SCAN_PAGE_SIZE)
            );

            foreach ($page as $id) {
                $lastId = (int) $id;
                $ids[] = $lastId;
            }
        } while (count($page) === self::SCAN_PAGE_SIZE);

        $this->allCustomerIdsSnapshot = $ids;

        return $ids;
    }

    /**
     * Drops the getAggregatesForAllCustomers()/getAllCustomerIds() snapshot - called by
     * Segment\SegmentMemberResolver at the start of a fresh top-level resolve (not a recursive
     * in_segment hop) and by its beginBatch()/endBatch(), the same points that previously reset
     * its own now-removed wrapper cache directly. Deliberately NOT time-bounded (unlike
     * percentileRanksCache's TTL): a resolve/batch can run longer than any fixed TTL, and the
     * whole point here is one consistent snapshot for its entire duration, the same tradeoff
     * SegmentMemberResolver's own cache already made before this moved here.
     */
    public function resetSnapshotCache(): void
    {
        $this->aggregatesSnapshot = null;
        $this->allCustomerIdsSnapshot = null;
    }
}
