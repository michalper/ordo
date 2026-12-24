<?php
declare(strict_types=1);

namespace Ordo\Automation\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\Cron\CustomerStoreFilter;
use Psr\Log\LoggerInterface;

/**
 * An ongoing earn/redeem points balance - distinct from Model\LoyaltyTierCalculator, which is
 * pure bronze/silver/gold tier derivation from spend with no points, no table, and no redemption
 * at all. A customer's real balance is always SUM(points_delta) over an append-only ledger
 * (ordo_loyalty_points_ledger), never a mutated running total - same shape as
 * Model\CampaignOutcomeLogger's own ledger. See docs/adr/0044.
 */
class LoyaltyPointsManager
{
    public const string TYPE_EARN = 'earn';
    public const string TYPE_REDEEM = 'redeem';
    public const string TYPE_EXPIRE = 'expire';

    public const int EXPIRY_PAGE_SIZE = 1000;

    /** redeem() and expiry share this per-customer lock, so they never interleave. */
    private const string CUSTOMER_LOCK_PREFIX = 'ordo_loyalty_redeem_customer_';

    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly Config $config,
        private readonly CouponGenerator $couponGenerator,
        private readonly LoggerInterface $logger,
        private readonly CustomerStoreFilter $customerStoreFilter
    ) {
    }

    public function getBalance(int $customerId): int
    {
        $connection = $this->resourceConnection->getConnection();
        $table = $this->resourceConnection->getTableName('ordo_loyalty_points_ledger');

        $sum = $connection->fetchOne(
            $connection->select()
                ->from($table, ['SUM(points_delta)'])
                ->where('customer_id = ?', $customerId)
        );

        return is_numeric($sum) ? (int) $sum : 0;
    }

    /**
     * Idempotent per order - sales_order_save_after (the event Observer\EarnLoyaltyPointsForOrder
     * listens to, see that class's own docblock for why not sales_order_place_after) can fire more
     * than once across an order's lifetime, so this checks for an existing earn row for the same
     * order_id before inserting a new one rather than relying on the caller to only call it once.
     *
     * That check-then-insert is itself only safe under a lock: two overlapping saves of the same
     * order (a retried place-order call, or an admin edit racing a webhook resave) could both pass
     * hasEarnedForOrder() before either finishes insertRow(), crediting the customer twice for one
     * order. A MySQL named lock, scoped per order, serializes the whole check+insert sequence - the
     * same pattern redeem() already uses for its own check-then-insert race, see that method's own
     * comment.
     *
     * @param int|null $storeId the order's store view: an order placed in the admin has no other way
     *   to tell which store's settings apply
     */
    public function earnForOrder(int $customerId, int $orderId, float $orderTotal, ?int $storeId = null): void
    {
        if (!$this->config->isLoyaltyPointsEnabled($storeId)) {
            return;
        }

        $connection = $this->resourceConnection->getConnection();
        $lockName = 'ordo_loyalty_earn_order_' . $orderId;

        // Fail closed (never credit) rather than risk two concurrent saves of the same order both
        // earning points - a missed earn can be noticed and corrected; a double-credit is real
        // money handed out twice.
        if (!(bool) $connection->fetchOne('SELECT GET_LOCK(?, 5)', [$lockName])) {
            $this->logger->error(sprintf(
                'Ordo_Automation: could not acquire the earn lock for order #%d - skipping points earn for this save.',
                $orderId
            ));
            return;
        }

        try {
            if ($this->hasEarnedForOrder($orderId)) {
                return;
            }

            $points = (int) floor($orderTotal * $this->config->getLoyaltyPointsPerDollar($storeId));
            if ($points <= 0) {
                return;
            }

            $this->insertRow($customerId, self::TYPE_EARN, $points, $orderId);
        } finally {
            // phpcs:ignore Magento2.SQL.RawQuery.FoundRawSql
            $connection->query('SELECT RELEASE_LOCK(?)', [$lockName]);
        }
    }

    /**
     * @throws LocalizedException if the feature is disabled/unconfigured, or the customer's
     *   balance is below the configured redemption cost - caught and reported as an ordinary
     *   {ok: false, reason} business outcome by both the REST and GraphQL transports, not a
     *   hard error.
     */
    public function redeem(int $customerId): string
    {
        if (!$this->config->isLoyaltyPointsEnabled()) {
            throw new LocalizedException(__('Loyalty points are not enabled.'));
        }

        $cost = $this->config->getLoyaltyPointsRedemptionCost();
        $ruleId = $this->config->getLoyaltyPointsRedemptionRuleId();
        if ($cost <= 0 || $ruleId <= 0) {
            throw new LocalizedException(__('Loyalty points redemption is not configured.'));
        }

        $connection = $this->resourceConnection->getConnection();
        $lockName = self::CUSTOMER_LOCK_PREFIX . $customerId;

        // The ledger is append-only with no single per-customer row a transaction could lock, so
        // a plain balance-check-then-insert has a real race: two near-simultaneous selfRedeem()
        // calls (double-click, or a client retry on a flaky request) could both read the same
        // balance, both pass the "enough points" check below, and both insert a redeem row,
        // letting the balance go negative for one redemption's worth of cost. A MySQL named lock
        // serializes the whole check+insert sequence per customer instead - the same pattern
        // Model\LeadRouting\LeadAssigner uses for its own read-then-write race. 5s is generous for
        // a fast read+insert pair for a single customer.
        if (!(bool) $connection->fetchOne('SELECT GET_LOCK(?, 5)', [$lockName])) {
            throw new LocalizedException(__('Could not process this redemption right now - please try again.'));
        }

        try {
            if ($this->getBalance($customerId) < $cost) {
                throw new LocalizedException(__('Not enough points to redeem.'));
            }

            $couponCode = $this->couponGenerator->generate($ruleId, 'LOYALTY');
            $this->insertRow($customerId, self::TYPE_REDEEM, -$cost, null, $couponCode);

            return $couponCode;
        } finally {
            // phpcs:ignore Magento2.SQL.RawQuery.FoundRawSql
            $connection->query('SELECT RELEASE_LOCK(?)', [$lockName]);
        }
    }

    /**
     * Ages out earn rows older than $expiryDays, customer by customer (docs/adr/0122).
     *
     * Reads due earn rows a page at a time in the order the type/expired_at/created_at index
     * serves them; every customer on the page is then handled completely, so their rows drop out
     * of the next page. A customer whose lock is busy (a redemption in progress) or whose
     * expiry fails is left for the next run and excluded from the rest of this one.
     *
     * @param list<int>|null $storeIds only customers of these store views, null for all customers
     */
    public function expireOldEarnedPoints(int $expiryDays, ?array $storeIds = null): void
    {
        $connection = $this->resourceConnection->getConnection();
        $table = $this->resourceConnection->getTableName('ordo_loyalty_points_ledger');
        $cutoff = date('Y-m-d H:i:s', time() - $expiryDays * 86400);

        $leftForNextRun = [];
        do {
            $select = $connection->select()
                ->from($table, ['customer_id'])
                ->where('type = ?', self::TYPE_EARN)
                ->where('expired_at IS NULL')
                ->where('created_at <= ?', $cutoff)
                ->order('created_at ASC')
                ->limit(self::EXPIRY_PAGE_SIZE);
            $this->customerStoreFilter->apply($select, 'customer_id', $storeIds);
            if ($leftForNextRun !== []) {
                $select->where('customer_id NOT IN (?)', array_keys($leftForNextRun));
            }
            $customerIds = $connection->fetchCol($select);

            $dueCustomerIds = array_unique(
                array_map(static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0, $customerIds)
            );
            foreach ($dueCustomerIds as $customerId) {
                if (!$this->expireForCustomer($customerId, $cutoff)) {
                    $leftForNextRun[$customerId] = true;
                }
            }
        } while (count($customerIds) === self::EXPIRY_PAGE_SIZE);
    }

    /**
     * Expires one customer's due earn rows under the same per-customer lock redeem() takes and
     * in one transaction, so a redemption can never interleave with it.
     *
     * Redemptions and earlier expiries consume the oldest points first, so of the current
     * balance, the part the not-yet-due earn rows account for is still fresh; only what is left
     * above that can belong to the due rows. That remainder is expired, oldest due row first,
     * each row at most its own points - an old earn row a redemption already used up expires
     * nothing, instead of eating points earned recently.
     *
     * @return bool false if the customer was left for the next run
     */
    private function expireForCustomer(int $customerId, string $cutoff): bool
    {
        $connection = $this->resourceConnection->getConnection();
        $table = $this->resourceConnection->getTableName('ordo_loyalty_points_ledger');
        $lockName = self::CUSTOMER_LOCK_PREFIX . $customerId;

        if (!(bool) $connection->fetchOne('SELECT GET_LOCK(?, 5)', [$lockName])) {
            $this->logger->warning(sprintf(
                'Ordo_Automation: could not acquire the points lock for customer #%d'
                . ' - their points expire on the next run.',
                $customerId
            ));
            return false;
        }

        try {
            $connection->beginTransaction();
            try {
                $dueRows = $connection->fetchAll(
                    $connection->select()
                        ->from($table, ['entity_id', 'points_delta', 'created_at'])
                        ->where('customer_id = ?', $customerId)
                        ->where('type = ?', self::TYPE_EARN)
                        ->where('expired_at IS NULL')
                        ->where('created_at <= ?', $cutoff)
                        ->order(['created_at ASC', 'entity_id ASC'])
                );
                $stillFresh = $connection->fetchOne(
                    $connection->select()
                        ->from($table, ['SUM(points_delta)'])
                        ->where('customer_id = ?', $customerId)
                        ->where('type = ?', self::TYPE_EARN)
                        ->where('expired_at IS NULL')
                        ->where('created_at > ?', $cutoff)
                );
                $expirable = max(0, $this->getBalance($customerId) - (is_numeric($stillFresh) ? (int) $stillFresh : 0));

                $expiredIds = [];
                foreach ($dueRows as $row) {
                    /** @var array{entity_id: string, points_delta: string, created_at: string} $row */
                    $toExpire = min((int) $row['points_delta'], $expirable);
                    if ($toExpire > 0) {
                        $note = sprintf('Points earned on %s expired.', $row['created_at']);
                        $this->insertRow($customerId, self::TYPE_EXPIRE, -$toExpire, null, null, $note);
                        $expirable -= $toExpire;
                    }
                    $expiredIds[] = (int) $row['entity_id'];
                }

                if ($expiredIds !== []) {
                    $connection->update(
                        $table,
                        ['expired_at' => date('Y-m-d H:i:s')],
                        ['entity_id IN (?)' => $expiredIds]
                    );
                }
                $connection->commit();
            } catch (\Throwable $e) {
                $connection->rollBack();
                $this->logger->error(sprintf(
                    'Ordo_Automation: expiring loyalty points for customer #%d failed: %s',
                    $customerId,
                    $e->getMessage()
                ));
                return false;
            }
        } finally {
            // phpcs:ignore Magento2.SQL.RawQuery.FoundRawSql
            $connection->query('SELECT RELEASE_LOCK(?)', [$lockName]);
        }

        return true;
    }

    /**
     * A plain, order-less earn row - unlike earnForOrder(), there's no order_id to key an
     * idempotency check against, so this is NOT idempotent: a campaign action calling this is
     * responsible for its own frequency cap (FrequencyCapManager, or the trigger's own
     * once-per-occurrence nature) if "award it twice" is a real risk for how it's wired. $reason
     * is stored only via the same log line insertRow() already writes for expireOldEarnedPoints(),
     * not a new column - this is a notable event worth a log line, not data the ledger itself
     * needs to answer any question (unlike order_id, nothing reads a bonus's reason back later).
     */
    public function awardBonus(int $customerId, int $points, string $reason): void
    {
        if (!$this->config->isLoyaltyPointsEnabled() || $points <= 0) {
            return;
        }

        $this->insertRow($customerId, self::TYPE_EARN, $points, null, null, $reason);
    }

    /**
     * The customer's newest ledger rows first, for the storefront "My Points" page - each with
     * the order's own increment id when the row came from an order.
     *
     * @return array<int, array{type: string, points_delta: int, created_at: string,
     *   order_increment_id: ?string, coupon_code: ?string}>
     */
    public function getHistory(int $customerId, int $limit): array
    {
        $connection = $this->resourceConnection->getConnection();
        $select = $connection->select()
            ->from(
                ['ledger' => $this->resourceConnection->getTableName('ordo_loyalty_points_ledger')],
                ['type', 'points_delta', 'created_at', 'coupon_code']
            )
            ->joinLeft(
                ['sales_order' => $this->resourceConnection->getTableName('sales_order')],
                'sales_order.entity_id = ledger.order_id',
                ['order_increment_id' => 'increment_id']
            )
            ->where('ledger.customer_id = ?', $customerId)
            ->order(['ledger.created_at DESC', 'ledger.entity_id DESC'])
            ->limit($limit);

        $text = static fn (mixed $value): ?string => is_scalar($value) ? (string) $value : null;

        $history = [];
        foreach ($connection->fetchAll($select) as $row) {
            if (!is_array($row)) {
                continue;
            }

            $history[] = [
                'type' => $text($row['type'] ?? null) ?? '',
                'points_delta' => is_numeric($row['points_delta'] ?? null) ? (int) $row['points_delta'] : 0,
                'created_at' => $text($row['created_at'] ?? null) ?? '',
                'order_increment_id' => $text($row['order_increment_id'] ?? null),
                'coupon_code' => $text($row['coupon_code'] ?? null),
            ];
        }

        return $history;
    }

    private function hasEarnedForOrder(int $orderId): bool
    {
        $connection = $this->resourceConnection->getConnection();
        $table = $this->resourceConnection->getTableName('ordo_loyalty_points_ledger');

        $count = $connection->fetchOne(
            $connection->select()
                ->from($table, ['COUNT(*)'])
                ->where('order_id = ?', $orderId)
                ->where('type = ?', self::TYPE_EARN)
        );

        return (int) $count > 0;
    }

    private function insertRow(
        int $customerId,
        string $type,
        int $pointsDelta,
        ?int $orderId = null,
        ?string $couponCode = null,
        ?string $reason = null
    ): void {
        $connection = $this->resourceConnection->getConnection();
        $connection->insert($this->resourceConnection->getTableName('ordo_loyalty_points_ledger'), [
            'customer_id' => $customerId,
            'type' => $type,
            'points_delta' => $pointsDelta,
            'order_id' => $orderId,
            'coupon_code' => $couponCode,
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        if ($reason !== null) {
            $this->logger->info(sprintf('Ordo_Automation: loyalty points ledger (%s): %s', $type, $reason));
        }
    }
}
