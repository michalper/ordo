<?php
declare(strict_types=1);

namespace Ordo\Automation\Cron;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Sales\Model\Order;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\Cron\BatchedRowDeleter;
use Ordo\Automation\Model\Cron\CronRunLogger;

/**
 * Deletes rows older than the reminder history retention (default 90 days) from the per-feature
 * "already reminded" logs. Each log also stops a second send, so a table is pruned only past the
 * point where its feature could pick the same thing up again:
 *
 * - offer expiry: the send day is one fixed date, never matched again later.
 * - reorder: a cycle stays due every day after its expected date for as long as the customer
 *   doesn't reorder; only the reminder sent since the last order stops a repeat. So only rows that
 *   no longer guard their cycle (it was deleted, or the customer ordered again since) are deleted,
 *   using the same condition as ReorderCycle\Collection::addNotRemindedSinceLastOrderFilter().
 * - checkout and cart abandonment: Magento deletes a cart untouched for "Quote Lifetime" days, and a cart
 *   that is touched again counts as newly abandoned anyway - never older than that lifetime.
 * - browse abandonment: the views it reacts to are kept for the tracking retention - never older.
 * - wishlist abandonment: never older than delay + max age; skipped while any store has max age 0
 *   (no limit), because then a years-old wishlist item is still eligible.
 * - credit limit alerts: never inside the cooldown.
 * - loyalty points expiring: never inside the warning window (the points expire right after it).
 * - stalled payment: one reminder per order ever and no upper age, so only rows whose order has
 *   left the pending payment state are deleted.
 */
class PruneReminderLogs
{
    private const string QUOTE_LIFETIME_DAYS = 'checkout/cart/delete_quote_after';

    public function __construct(
        private readonly Config $config,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly StoreManagerInterface $storeManager,
        private readonly ResourceConnection $resourceConnection,
        private readonly BatchedRowDeleter $batchedRowDeleter,
        private readonly CronRunLogger $cronRunLogger
    ) {
    }

    public function execute(): void
    {
        $retentionDays = $this->config->getReminderLogRetentionDays();
        $deadline = $this->batchedRowDeleter->deadline();
        $deleted = [];

        foreach ($this->tables() as $table => [$column, $minimumDays, $extraWhere]) {
            if ($minimumDays === null) {
                continue;
            }
            $days = max($retentionDays, $minimumDays + 1);
            $where = [$column . ' < ?' => date('Y-m-d H:i:s', (int) strtotime("-{$days} days"))];
            if ($extraWhere !== null) {
                $where[] = $extraWhere;
            }
            $deleted[] = $table . ' ' . $this->batchedRowDeleter->deleteWhere($table, $where, $deadline);
        }

        $this->cronRunLogger->logSummary(sprintf(
            'pruned reminder history older than %d days (%s)',
            $retentionDays,
            implode(', ', $deleted)
        ));
    }

    /**
     * Table => [timestamp column, days its feature still reads (null = do not prune), extra condition].
     *
     * @return array<string, array{string, int|null, string|null}>
     */
    private function tables(): array
    {
        $wishlistMaxAge = $this->minAcrossStores(
            fn (?int $storeId): int => $this->config->getWishlistAbandonmentMaxAgeDays($storeId)
        );

        $quoteLifetime = $this->maxAcrossStores(fn (?int $storeId): int => $this->quoteLifetimeDays($storeId));

        return [
            'ordo_reorder_reminder_log' => ['sent_at', 0, $this->reorderReminderNoLongerGuardsItsCycle()],
            'ordo_offer_reminder_log' => ['sent_at', 0, null],
            'ordo_checkout_abandoned_reminder_log' => ['sent_at', $quoteLifetime, null],
            'ordo_abandoned_cart_reminder_log' => ['sent_at', $quoteLifetime, null],
            'ordo_browse_abandoned_reminder_log' => ['sent_at', $this->maxAcrossStores(
                fn (?int $storeId): int => $this->config->getTrackingRetentionDays($storeId)
            ), null],
            'ordo_wishlist_abandoned_reminder_log' => ['sent_at', $wishlistMaxAge === 0 ? null : $this->maxAcrossStores(
                fn (?int $storeId): int => $this->config->getWishlistAbandonmentDelayDays($storeId)
                    + $this->config->getWishlistAbandonmentMaxAgeDays($storeId)
            ), null],
            'ordo_credit_limit_alert_log' => ['sent_at', $this->maxAcrossStores(
                fn (?int $storeId): int => $this->config->getCreditLimitAlertCooldownDays($storeId)
            ), null],
            'ordo_loyalty_points_expiring_reminder_log' => ['dispatched_at', $this->maxAcrossStores(
                fn (?int $storeId): int => $this->config->getLoyaltyPointsExpiryWarningDays($storeId)
            ), null],
            'ordo_stalled_payment_reminder_log' => ['sent_at', 0, $this->orderNoLongerPendingPayment()],
        ];
    }

    private function quoteLifetimeDays(?int $storeId): int
    {
        $value = $this->scopeConfig->getValue(self::QUOTE_LIFETIME_DAYS, ScopeInterface::SCOPE_STORE, $storeId);

        return is_numeric($value) ? (int) $value : 0;
    }

    private function reorderReminderNoLongerGuardsItsCycle(): string
    {
        $connection = $this->resourceConnection->getConnection();
        $logTable = $connection->quoteIdentifier($this->resourceConnection->getTableName('ordo_reorder_reminder_log'));

        return sprintf(
            'NOT EXISTS (SELECT 1 FROM %s AS c WHERE c.entity_id = %s.reorder_cycle_id'
                . ' AND %s.sent_at >= DATE_ADD(c.last_order_date, INTERVAL 1 DAY))',
            $connection->quoteIdentifier($this->resourceConnection->getTableName('ordo_reorder_cycle')),
            $logTable,
            $logTable
        );
    }

    private function orderNoLongerPendingPayment(): string
    {
        $connection = $this->resourceConnection->getConnection();

        return sprintf(
            'NOT EXISTS (SELECT 1 FROM %s AS o WHERE o.entity_id = %s.order_id AND %s)',
            $connection->quoteIdentifier($this->resourceConnection->getTableName('sales_order')),
            $connection->quoteIdentifier($this->resourceConnection->getTableName('ordo_stalled_payment_reminder_log')),
            $connection->quoteInto('o.state = ?', Order::STATE_PENDING_PAYMENT)
        );
    }

    /**
     * @param callable(?int): int $value
     */
    private function maxAcrossStores(callable $value): int
    {
        return max($this->valuesAcrossStores($value));
    }

    /**
     * @param callable(?int): int $value
     */
    private function minAcrossStores(callable $value): int
    {
        return min($this->valuesAcrossStores($value));
    }

    /**
     * The default scope plus every store view, since each can override the setting.
     *
     * @param callable(?int): int $value
     * @return non-empty-list<int>
     */
    private function valuesAcrossStores(callable $value): array
    {
        $values = [$value(null)];
        foreach ($this->storeManager->getStores() as $store) {
            $values[] = $value((int) $store->getId());
        }

        return $values;
    }
}
