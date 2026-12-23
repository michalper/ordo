<?php
declare(strict_types=1);

namespace Ordo\Automation\Model;

use Magento\Framework\App\ResourceConnection;

/**
 * Sent/converted stats per campaign (and split-test variant) — the campaign-scoped counterpart
 * of Model\TriggerOutcomeLogger, same shape and same first-plausible-match attribution
 * philosophy (see that class's own docblock). "Converted" means the customer placed an order
 * after being sent this campaign — see Observer\RecordCampaignOutcome, which sets acted_at/
 * order_id once that happens.
 *
 * Additive to ordo_message_log (which already records the send itself via
 * Model\Sms\MessageLogWriter::recordSent()) — this table exists purely to answer "did this
 * campaign convert," the same way ordo_trigger_outcome_log is additive to each cron trigger's
 * own narrow dedup log.
 */
class CampaignOutcomeLogger implements OutcomeLoggerInterface
{
    use CountsCreditedOrdersTrait;
    use CreditsSendsToOrderTrait;

    private const int DEFAULT_LOOKBACK_DAYS = 30;

    public function __construct(
        private readonly ResourceConnection $resourceConnection
    ) {
    }

    /**
     * $triggerOrderId, when given, is the real order whose own dispatch produced this send (the
     * order_placed/referral_converted trigger's own context carries it) — closes the race
     * Observer\RecordCampaignOutcome can otherwise miss: campaign dispatch is async
     * (Model\Queue\CampaignDispatchPublisher, no RabbitMQ guarantee under the default DB queue
     * driver — see AGENTS.md), so by the time THIS send actually lands, the customer's own next
     * real order can already have saved (and fired sales_order_save_after) BEFORE this row even
     * existed for that observer to mark — nothing re-checks an un-acted row afterward in that
     * path, so a genuine conversion would otherwise be silently and permanently lost (confirmed
     * via a real local reproduction: sent=1/converted=0 forever once the send lands after the
     * order it should have been matched to; see docs/adr/0012-campaign-conversion-write-time-
     * catch-up.md). Checking right here, at write time, closes the gap at zero lag and zero
     * steady-state cost — no polling cron needed, since this is the one and only place a 'sent'
     * row is ever created (see that ADR for the earlier, rejected polling-cron approach and why).
     *
     * Matches an order with entity_id STRICTLY GREATER than $triggerOrderId, not just "any other
     * order" — Magento's own auto-increment order ids mean "greater" means "placed later", which
     * is what "conversion" actually requires. A plain exclusion (entity_id != $triggerOrderId)
     * would wrongly match an OLDER order too - e.g. the same campaign's own later re-dispatch for
     * a second order would otherwise immediately (and wrongly) credit itself with the customer's
     * FIRST, already-attributed order, double-crediting a conversion that already happened.
     *
     * $triggerOrderId is also persisted on the inserted row itself (trigger_order_id) - the
     * inverse race from the one this method's catch-up closes: markActed() uses it to refuse
     * crediting a row to the exact order whose own dispatch produced it, in case that dispatch
     * resolves (and inserts this row) before this same order's own sales_order_save_after fires.
     */
    public function logSent(int $campaignId, ?string $variant, int $customerId, ?int $triggerOrderId = null): void
    {
        $this->insertOutcomeRow($campaignId, $variant, $customerId, $triggerOrderId, false);
    }

    /**
     * The holdout counterpart of logSent() — CampaignDispatcher::runCampaign() calls this instead
     * of ever running an action, once a customer lands in a campaign's deliberate no-send holdout
     * group (Model\Campaign\HoldoutSelector, docs/adr/0057). variant is always null here: a
     * held-out customer was never routed into any split action's variant, there's nothing to
     * attribute. The same catch-up/markActed() machinery logSent() uses still applies afterward -
     * a held-out customer's own later order still needs to count toward this group's organic
     * conversion rate (getHoldoutStats()), exactly the number this feature exists to produce.
     */
    public function logHeldOut(int $campaignId, int $customerId, ?int $triggerOrderId = null): void
    {
        $this->insertOutcomeRow($campaignId, null, $customerId, $triggerOrderId, true);
    }

    private function insertOutcomeRow(
        int $campaignId,
        ?string $variant,
        int $customerId,
        ?int $triggerOrderId,
        bool $isHoldout
    ): void {
        $connection = $this->resourceConnection->getConnection();
        $connection->insert($this->resourceConnection->getTableName('ordo_campaign_outcome_log'), [
            'campaign_id' => $campaignId,
            'variant' => $variant,
            'customer_id' => $customerId,
            'sent_at' => date('Y-m-d H:i:s'),
            'trigger_order_id' => $triggerOrderId,
            'is_holdout' => $isHoldout,
        ]);

        if ($triggerOrderId === null) {
            return;
        }

        $orderTable = $this->resourceConnection->getTableName('sales_order');
        /** @var array{entity_id: string|int}|false $order */
        $order = $connection->fetchRow(
            $connection->select()
                ->from($orderTable, ['entity_id'])
                ->where('customer_id = ?', $customerId)
                ->where('entity_id > ?', $triggerOrderId)
                ->order('entity_id ASC')
                ->limit(1)
        );

        if ($order) {
            $this->markActed($customerId, (int) $order['entity_id']);
        }
    }

    /**
     * Marks the most recent un-acted outcome row(s) for this customer — across any campaign,
     * within the lookback window — as converted by the given order. First-plausible match, not
     * exact attribution: good enough for directional response-rate stats, same as
     * TriggerOutcomeLogger::markActed().
     *
     * Excludes any row whose own trigger_order_id is this exact $orderId — a campaign still
     * enabled for order_placed dispatches again on every order, so a customer's own current order
     * can race its own (async, queue-consumed) dispatch: if that dispatch's logSent() lands before
     * this same order's own sales_order_save_after fires Observer\RecordCampaignOutcome, the fresh
     * row it just wrote would otherwise look like any other un-acted row and get credited to the
     * very order that caused it — a logical impossibility (confirmed via a real CI run showing
     * converted=2 instead of 1 in AdminCampaignFunnelReflectsRealSendAndConversionTest). "IS NULL
     * OR <>", not a bare "<>" — MySQL's "NULL <> x" is NULL/false, which would otherwise wrongly
     * exclude every row with no trigger order at all (every trigger type other than
     * order_placed/referral_converted, and every row logged before this column existed).
     *
     * Only a send made before the order was placed counts: sales_order_save_after also fires when
     * an old order is saved again (invoiced, shipped, commented on), and without this a campaign
     * sent in between was credited with an order it cannot have caused. The exception is a send
     * triggered by an earlier order than this one: the queue may deliver it after this order was
     * already placed, and docs/adr/0012 counts that as a conversion.
     */
    public function markActed(int $customerId, int $orderId, int $lookbackDays = self::DEFAULT_LOOKBACK_DAYS): void
    {
        $this->creditSends('ordo_campaign_outcome_log', $customerId, $orderId, $lookbackDays, [
            '(trigger_order_id IS NULL OR trigger_order_id <> ?)' => $orderId,
            sprintf('(%s OR trigger_order_id < %d)', $this->sentBeforeOrder($orderId), $orderId),
        ]);
    }

    /**
     * Sent/converted/conversion_rate/revenue, grouped by variant (empty-string key '' used for
     * the null/no-split variant, since array keys can't be null) — null $campaignId aggregates
     * across every campaign instead, one row per campaign_id+variant pair.
     *
     * Excludes is_holdout rows — a deliberately-held-out customer (Model\Campaign\HoldoutSelector,
     * docs/adr/0057) was never actually sent anything, so counting their row here would skew
     * "sent"/"conversion_rate" for every existing caller of this method (the campaign funnel
     * report, SplitWinnerCalculator's auto-winner decision). getHoldoutStats() below is the
     * deliberate counterpart that reads is_holdout rows exclusively.
     *
     * revenue sums base_grand_total, not grand_total — same reasoning as
     * CreditLimitCalculator's own base_total_due choice: a multi-store install can have orders
     * placed under more than one currency, and summing the order-currency grand_total would mix
     * them into one meaningless number.
     *
     * @return array<int, array{
     *     campaign_id: int,
     *     variant: string|null,
     *     sent: int,
     *     converted: int,
     *     conversion_rate: float,
     *     revenue: float
     * }>
     */
    public function getStats(?int $campaignId = null): array
    {
        $connection = $this->resourceConnection->getConnection();
        $outcomeTable = $this->resourceConnection->getTableName('ordo_campaign_outcome_log');

        $select = $connection->select()
            ->from(['o' => $outcomeTable], [
                'campaign_id',
                'variant',
                'sent' => 'COUNT(*)',
            ])
            ->where('o.is_holdout = ?', 0)
            ->group(['campaign_id', 'variant']);

        if ($campaignId !== null) {
            $select->where('o.campaign_id = ?', $campaignId);
        }

        /**
         * @var array<int, array{
         *     campaign_id: string|int,
         *     variant: string|null,
         *     sent: string|int
         * }> $rows
         */
        $rows = $connection->fetchAll($select);
        $orders = $this->creditedOrders(
            'ordo_campaign_outcome_log',
            ['campaign_id', 'variant'],
            ['is_holdout = ?' => 0] + ($campaignId !== null ? ['campaign_id = ?' => $campaignId] : [])
        );

        // Pruned sends (Cron\PruneCampaignOutcomeLog, docs/adr/0137) never converted, so they add
        // to "sent" only - including campaigns/variants whose sends were all pruned.
        $prunedSent = $this->prunedSentCounts($campaignId, false);
        foreach ($rows as $index => $row) {
            $key = $row['campaign_id'] . '|' . ($row['variant'] ?? '');
            $rows[$index]['sent'] = (int) $row['sent'] + ($prunedSent[$key]['sent'] ?? 0);
            unset($prunedSent[$key]);
        }
        foreach ($prunedSent as $pruned) {
            $rows[] = [
                'campaign_id' => $pruned['campaign_id'],
                'variant' => $pruned['variant'],
                'sent' => $pruned['sent'],
            ];
        }

        $stats = [];
        foreach ($rows as $row) {
            $sent = (int) $row['sent'];
            $credited = $orders[$row['campaign_id'] . '|' . ($row['variant'] ?? '')]
                ?? ['orders' => 0, 'revenue' => 0.0];

            $stats[] = [
                'campaign_id' => (int) $row['campaign_id'],
                'variant' => $row['variant'],
                'sent' => $sent,
                'converted' => $credited['orders'],
                'conversion_rate' => $sent > 0 ? round($credited['orders'] / $sent * 100, 1) : 0.0,
                'revenue' => $credited['revenue'],
            ];
        }

        return $stats;
    }

    /**
     * Sends pruned into ordo_campaign_outcome_rollup, keyed "campaign_id|variant" (variant ''
     * for none).
     *
     * @return array<string, array{campaign_id: int, variant: string|null, sent: int}>
     */
    private function prunedSentCounts(?int $campaignId, bool $holdout): array
    {
        $connection = $this->resourceConnection->getConnection();
        $select = $connection->select()
            ->from(
                $this->resourceConnection->getTableName('ordo_campaign_outcome_rollup'),
                ['campaign_id', 'variant', 'sent']
            )
            ->where('is_holdout = ?', (int) $holdout);
        if ($campaignId !== null) {
            $select->where('campaign_id = ?', $campaignId);
        }

        /** @var array<int, array{campaign_id: int|string, variant: string, sent: int|string}> $rows */
        $rows = $connection->fetchAll($select);

        $counts = [];
        foreach ($rows as $row) {
            $counts[$row['campaign_id'] . '|' . $row['variant']] = [
                'campaign_id' => (int) $row['campaign_id'],
                'variant' => $row['variant'] === '' ? null : $row['variant'],
                'sent' => (int) $row['sent'],
            ];
        }

        return $counts;
    }

    /**
     * Same shape as getStats(), but bounded to sent_at within [$from, $to) and grouped by
     * campaign_id only (not campaign_id+variant) — for ranking campaigns against each other and
     * their own trailing baseline (Cron\DetectAnomalies, see docs/adr/0025), the same "ignore the
     * variant axis" choice Model\ResourceModel\CampaignComparison\Grid\Collection already made for
     * the same reason: this answers a per-campaign question, not a per-variant one. getStats()
     * itself is left untouched (all-time, variant-grouped) rather than retrofitting a nullable
     * date range onto it and every one of its existing call sites.
     *
     * @return array<int, array{
     *     campaign_id: int,
     *     sent: int,
     *     converted: int,
     *     conversion_rate: float,
     *     revenue: float
     * }>
     */
    public function getStatsForWindow(\DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $connection = $this->resourceConnection->getConnection();
        $outcomeTable = $this->resourceConnection->getTableName('ordo_campaign_outcome_log');

        $select = $connection->select()
            ->from(['o' => $outcomeTable], [
                'campaign_id',
                'sent' => 'COUNT(*)',
            ])
            ->where('o.is_holdout = ?', 0)
            ->where('o.sent_at >= ?', $from->format('Y-m-d H:i:s'))
            ->where('o.sent_at < ?', $to->format('Y-m-d H:i:s'))
            ->group('campaign_id');

        /**
         * @var array<int, array{
         *     campaign_id: string|int,
         *     sent: string|int
         * }> $rows
         */
        $rows = $connection->fetchAll($select);
        $orders = $this->creditedOrders(
            'ordo_campaign_outcome_log',
            ['campaign_id'],
            $this->sentInWindow($from, $to)
        );

        $stats = [];
        foreach ($rows as $row) {
            $sent = (int) $row['sent'];
            $credited = $orders[(string) $row['campaign_id']] ?? ['orders' => 0, 'revenue' => 0.0];

            $stats[(int) $row['campaign_id']] = [
                'campaign_id' => (int) $row['campaign_id'],
                'sent' => $sent,
                'converted' => $credited['orders'],
                'conversion_rate' => $sent > 0 ? round($credited['orders'] / $sent * 100, 1) : 0.0,
                'revenue' => $credited['revenue'],
            ];
        }

        return $stats;
    }

    /**
     * Orders and revenue of all campaigns together, each order once. Not the sum of getStats(): an
     * order placed after messages of two campaigns counts for both of them, but it is one order.
     *
     * @return array{orders: int, revenue: float}
     */
    public function getOrderTotals(): array
    {
        return $this->creditedOrders('ordo_campaign_outcome_log', [], ['is_holdout = ?' => 0])['']
            ?? ['orders' => 0, 'revenue' => 0.0];
    }

    /**
     * getOrderTotals() for the sends of a time window, the counterpart of getStatsForWindow().
     *
     * @return array{orders: int, revenue: float}
     */
    public function getOrderTotalsForWindow(\DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        return $this->creditedOrders('ordo_campaign_outcome_log', [], $this->sentInWindow($from, $to))['']
            ?? ['orders' => 0, 'revenue' => 0.0];
    }

    /**
     * @return array<string, int|string>
     */
    private function sentInWindow(\DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        return [
            'is_holdout = ?' => 0,
            'sent_at >= ?' => $from->format('Y-m-d H:i:s'),
            'sent_at < ?' => $to->format('Y-m-d H:i:s'),
        ];
    }

    /**
     * The holdout group's own organic conversion rate per campaign — the deliberate counterpart
     * to getStats() answering a different question (would these customers have converted anyway,
     * absent any campaign action at all). Never merged into getStats()'s own return shape: a
     * holdout row has no variant, no revenue attribution concept of its own (it was never sent
     * anything to attribute to), and mixing the two would make it trivial to accidentally compare
     * a holdout's conversion_rate against a sent variant's in the same loop without realizing
     * they come from disjoint customer groups answering different questions.
     *
     * No new admin grid for this - see docs/adr/0057 for why this data-only, no-UI scope was
     * chosen for v1. A future caller (e.g. the campaign funnel report) can read this directly.
     *
     * @return array<int, array{
     *     campaign_id: int,
     *     holdout_count: int,
     *     holdout_converted: int,
     *     holdout_conversion_rate: float
     * }>
     */
    public function getHoldoutStats(?int $campaignId = null): array
    {
        $connection = $this->resourceConnection->getConnection();
        $outcomeTable = $this->resourceConnection->getTableName('ordo_campaign_outcome_log');

        $select = $connection->select()
            ->from(['o' => $outcomeTable], [
                'campaign_id',
                'holdout_count' => 'COUNT(*)',
            ])
            ->where('o.is_holdout = ?', 1)
            ->group('campaign_id');

        if ($campaignId !== null) {
            $select->where('o.campaign_id = ?', $campaignId);
        }

        /**
         * @var array<int, array{
         *     campaign_id: string|int,
         *     holdout_count: string|int
         * }> $rows
         */
        $rows = $connection->fetchAll($select);
        $orders = $this->creditedOrders(
            'ordo_campaign_outcome_log',
            ['campaign_id'],
            ['is_holdout = ?' => 1] + ($campaignId !== null ? ['campaign_id = ?' => $campaignId] : [])
        );

        // Pruned holdout rows (docs/adr/0137) never converted: they add to the count only.
        $prunedByCampaign = [];
        foreach ($this->prunedSentCounts($campaignId, true) as $pruned) {
            $prunedByCampaign[$pruned['campaign_id']] = ($prunedByCampaign[$pruned['campaign_id']] ?? 0)
                + $pruned['sent'];
        }
        foreach ($rows as $index => $row) {
            $id = (int) $row['campaign_id'];
            $rows[$index]['holdout_count'] = (int) $row['holdout_count'] + ($prunedByCampaign[$id] ?? 0);
            unset($prunedByCampaign[$id]);
        }
        foreach ($prunedByCampaign as $id => $count) {
            $rows[] = ['campaign_id' => $id, 'holdout_count' => $count];
        }

        $stats = [];
        foreach ($rows as $row) {
            $count = (int) $row['holdout_count'];
            $converted = $orders[(string) $row['campaign_id']]['orders'] ?? 0;

            $stats[(int) $row['campaign_id']] = [
                'campaign_id' => (int) $row['campaign_id'],
                'holdout_count' => $count,
                'holdout_converted' => $converted,
                'holdout_conversion_rate' => $count > 0 ? round($converted / $count * 100, 1) : 0.0,
            ];
        }

        return $stats;
    }
}
