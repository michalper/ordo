<?php
declare(strict_types=1);

namespace Ordo\Automation\Model;

use Magento\Framework\App\ResourceConnection;

/**
 * Additive stats log for the 5 cron-driven triggers (reorder reminder, offer expiry, credit
 * limit alert, order approval, win-back) — purely for the admin dashboard's sent count/response
 * rate cards. Each trigger's own narrow log table (e.g. ordo_reorder_reminder_log) still exists
 * and still drives cooldown/dedup logic; this table is a separate, cross-trigger record of
 * "who got emailed" and "did they respond" that those tables don't have room for.
 *
 * "Responded" means the customer placed an order after being sent the trigger — see
 * Observer\RecordTriggerOutcome, which sets acted_at/order_id once that happens. First-plausible
 * match semantics: directional stats, not billing-grade attribution.
 */
class TriggerOutcomeLogger implements OutcomeLoggerInterface
{
    public const TRIGGER_REORDER_REMINDER = 'reorder_reminder';
    public const TRIGGER_OFFER_EXPIRY = 'offer_expiry';
    public const TRIGGER_CREDIT_LIMIT_ALERT = 'credit_limit_alert';
    public const TRIGGER_ORDER_APPROVAL = 'order_approval';
    public const TRIGGER_WIN_BACK = 'win_back';

    public const TRIGGER_TYPES = [
        self::TRIGGER_REORDER_REMINDER,
        self::TRIGGER_OFFER_EXPIRY,
        self::TRIGGER_CREDIT_LIMIT_ALERT,
        self::TRIGGER_ORDER_APPROVAL,
        self::TRIGGER_WIN_BACK,
    ];

    private const int DEFAULT_LOOKBACK_DAYS = 30;

    public function __construct(
        private readonly ResourceConnection $resourceConnection
    ) {
    }

    public function logSent(string $triggerType, int $customerId): void
    {
        $connection = $this->resourceConnection->getConnection();
        $connection->insert($this->resourceConnection->getTableName('ordo_trigger_outcome_log'), [
            'trigger_type' => $triggerType,
            'customer_id' => $customerId,
            'sent_at' => date('Y-m-d H:i:s'),
        ]);
    }

    /**
     * Marks the most recent un-acted outcome row(s) for this customer — across any trigger
     * type, within the lookback window — as responded to by the given order. First-plausible
     * match, not exact attribution: good enough for directional response-rate stats.
     *
     * Only a send made before the order was placed counts: sales_order_save_after also fires when
     * an old order is saved again (invoiced, shipped, commented on), and without this a reminder
     * sent in between was credited with an order it cannot have caused.
     */
    public function markActed(int $customerId, int $orderId, int $lookbackDays = self::DEFAULT_LOOKBACK_DAYS): void
    {
        $connection = $this->resourceConnection->getConnection();
        $table = $this->resourceConnection->getTableName('ordo_trigger_outcome_log');
        $cutoff = date('Y-m-d H:i:s', (int) strtotime("-{$lookbackDays} days"));
        $placedAt = $connection->select()
            ->from($this->resourceConnection->getTableName('sales_order'), ['created_at'])
            ->where('entity_id = ?', $orderId);

        $connection->update(
            $table,
            ['acted_at' => date('Y-m-d H:i:s'), 'order_id' => $orderId],
            [
                'customer_id = ?' => $customerId,
                'acted_at IS NULL',
                'sent_at >= ?' => $cutoff,
                sprintf('sent_at <= (%s)', $placedAt),
            ]
        );
    }

    /**
     * Per trigger_type: sent count, responded count, response rate percent, and estimated
     * recovered revenue — one aggregate query (left-joined to sales_order for grand_total), not
     * one per trigger, so the dashboard doesn't reintroduce the N+1 pattern the campaign trigger
     * stats were already fixed for.
     *
     * "Recovered revenue" is the sum of base_grand_total (not grand_total) for orders matched via
     * markActed() — same reasoning as CampaignOutcomeLogger::getStats()'s own revenue column: a
     * multi-store install can have orders placed under more than one currency, and summing the
     * order-currency grand_total would mix them into one meaningless number. Same
     * first-plausible-match semantics as response rate: directional, not billing-grade
     * attribution (an order matched to a trigger isn't proof the trigger caused it).
     *
     * @return array<string, array{sent: int, responded: int, response_rate: float, recovered_revenue: float}>
     */
    public function getStats(): array
    {
        $connection = $this->resourceConnection->getConnection();
        $outcomeTable = $this->resourceConnection->getTableName('ordo_trigger_outcome_log');
        $orderTable = $this->resourceConnection->getTableName('sales_order');

        /**
         * @var array<int, array{
         *     trigger_type: string,
         *     sent: string|int,
         *     responded: string|int,
         *     recovered_revenue: string|null
         * }> $rows
         */
        $rows = $connection->fetchAll(
            $connection->select()
                ->from(['o' => $outcomeTable], [
                    'trigger_type',
                    'sent' => 'COUNT(*)',
                    'responded' => 'SUM(CASE WHEN o.acted_at IS NOT NULL THEN 1 ELSE 0 END)',
                    'recovered_revenue' => 'SUM(so.base_grand_total)',
                ])
                ->joinLeft(['so' => $orderTable], 'so.entity_id = o.order_id', [])
                ->group('trigger_type')
        );

        // Pruned sends (Cron\PruneTriggerOutcomeLog, docs/adr/0137) never led to an order, so they add
        // to "sent" only.
        /** @var array<string, int|string> $prunedSent */
        $prunedSent = $connection->fetchPairs(
            $connection->select()->from(
                $this->resourceConnection->getTableName('ordo_trigger_outcome_rollup'),
                ['trigger_type', 'sent']
            )
        );

        $statsByTrigger = [];
        foreach ($rows as $row) {
            $sent = (int) $row['sent'] + (int) ($prunedSent[$row['trigger_type']] ?? 0);
            $responded = (int) $row['responded'];

            $statsByTrigger[$row['trigger_type']] = [
                'sent' => $sent,
                'responded' => $responded,
                'response_rate' => $sent > 0 ? round($responded / $sent * 100, 1) : 0.0,
                'recovered_revenue' => $row['recovered_revenue'] !== null ? (float) $row['recovered_revenue'] : 0.0,
            ];
        }

        foreach (self::TRIGGER_TYPES as $triggerType) {
            $statsByTrigger[$triggerType] ??= [
                'sent' => (int) ($prunedSent[$triggerType] ?? 0),
                'responded' => 0,
                'response_rate' => 0.0,
                'recovered_revenue' => 0.0,
            ];
        }

        return $statsByTrigger;
    }
}
