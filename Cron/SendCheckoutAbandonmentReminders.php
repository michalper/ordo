<?php
declare(strict_types=1);

namespace Ordo\Automation\Cron;

use Magento\Framework\App\ResourceConnection;
use Magento\Store\Model\StoreManagerInterface;
use Ordo\Automation\Api\Data\CampaignTriggerInterface;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\CampaignDispatcher;
use Ordo\Automation\Model\Cron\CronRunLogger;
use Ordo\Automation\Model\Cron\ReminderLogStore;
use Ordo\Automation\Model\Cron\RunTimeBudget;

/**
 * A stronger, later-funnel signal than Cron\SendAbandonedCartReminders' own "cart_abandoned":
 * finds active, registered-customer quotes that (a) have had no activity for `delay_minutes`,
 * (b) are tied to a `checkout_start` tracked event (`ordo_visitor_event`, no `event_key` - see
 * view/frontend/web/js/tracker.js's own docblock) at or after the quote's own creation, and
 * (c) have no order placed since the quote started - then dispatches the "checkout_abandoned"
 * campaign trigger, capped per quote the same way cart_abandoned's own fixed reminder caps per
 * cart. Deliberately dispatches a trigger only, with no built-in reminder email of its own (same
 * reasoning as Cron\SendBrowseAbandonmentReminders) - a store wires whatever action it wants onto
 * the trigger via the campaign builder, without this cron needing to know what to send.
 *
 * Deliberately NOT built on AbstractCappedTriggerDispatchCron (its context shape hardcodes a
 * per-item event_key/product_sku, which checkout_start has none of) or
 * AbstractTriggerRowClaimedDispatchCron (that's for triggers scoped to one specific campaign_id,
 * not this dispatch()-fan-out-to-every-campaign shape) - same "structurally similar but not
 * identical, don't force it into an existing abstraction" precedent docs/adr/0065 and
 * Cron\SendLoyaltyPointsExpiringReminders's own docblock already establish.
 *
 * @phpstan-type CheckoutAbandonedRow array{
 *     quote_id: int|string,
 *     customer_id: int|string,
 *     base_subtotal: float|string,
 *     reminders_sent: int|string
 * }
 */
class SendCheckoutAbandonmentReminders
{
    private const string LOG_TABLE = 'ordo_checkout_abandoned_reminder_log';

    /** The cron group runs its jobs one after another; carts not reached are due again next run. */
    private const int RUN_SECONDS = 240;

    public function __construct(
        private readonly Config $config,
        private readonly ResourceConnection $resourceConnection,
        private readonly CampaignDispatcher $campaignDispatcher,
        private readonly CronRunLogger $cronRunLogger,
        private readonly ReminderLogStore $reminderLogStore,
        private readonly StoreManagerInterface $storeManager,
        private readonly RunTimeBudget $runTimeBudget
    ) {
    }

    /**
     * Store view by store view, same as Cron\SendAbandonedCartReminders: every setting here can be
     * set per store view, and a cron run has no store of its own - reading them once applied the
     * default store view's values to every store's carts.
     */
    public function execute(): void
    {
        // With no campaign listening a claimed cart would only use up its reminder (docs/adr/0135).
        if (!$this->campaignDispatcher->hasCampaignsForTrigger(CampaignTriggerInterface::TRIGGER_CHECKOUT_ABANDONED)) {
            return;
        }

        $deadline = $this->runTimeBudget->deadline(self::RUN_SECONDS);
        $dispatched = 0;
        foreach ($this->storeManager->getStores() as $store) {
            if ($this->runTimeBudget->isPast($deadline)) {
                break;
            }
            $dispatched += $this->dispatchForStore((int) $store->getId(), $deadline);
        }

        $this->cronRunLogger->logSummary(sprintf('dispatched %d checkout_abandoned trigger(s)', $dispatched));
    }

    private function dispatchForStore(int $storeId, int $deadline): int
    {
        if (!$this->config->isCheckoutAbandonmentEnabled($storeId)) {
            return 0;
        }

        $maxReminders = $this->config->getCheckoutAbandonmentMaxReminders($storeId);
        $rows = $this->fetchDueRows($storeId, $maxReminders);

        $dispatched = 0;
        foreach ($rows as $row) {
            if ($this->runTimeBudget->isPast($deadline)) {
                break;
            }

            $quoteId = (int) $row['quote_id'];
            $logRow = ['quote_id' => $quoteId, 'sent_at' => date('Y-m-d H:i:s')];

            try {
                $claimed = $this->reminderLogStore->claimAndRunUnderLimit(
                    self::LOG_TABLE,
                    ['quote_id = ?' => $quoteId],
                    $maxReminders,
                    $logRow,
                    function () use ($row): void {
                        $this->campaignDispatcher->dispatch(
                            CampaignTriggerInterface::TRIGGER_CHECKOUT_ABANDONED,
                            [
                                'customer_id' => (int) $row['customer_id'],
                                'cart_subtotal' => (float) $row['base_subtotal'],
                            ]
                        );
                    }
                );
            } catch (\Throwable $e) {
                $this->cronRunLogger->logFailure(
                    sprintf('dispatch checkout_abandoned trigger for quote #%d', $quoteId),
                    $e
                );
                continue;
            }

            if ($claimed) {
                $dispatched++;
            }
        }

        return $dispatched;
    }

    /**
     * @return array<int, CheckoutAbandonedRow>
     */
    private function fetchDueRows(int $storeId, int $maxReminders): array
    {
        $delayMinutes = $this->config->getCheckoutAbandonmentDelayMinutes($storeId);
        $minSubtotal = $this->config->getCheckoutAbandonmentMinSubtotal($storeId);
        $cutoff = date('Y-m-d H:i:s', (int) strtotime("-{$delayMinutes} minutes"));

        $connection = $this->resourceConnection->getConnection();
        $quoteTable = $this->resourceConnection->getTableName('quote');
        $eventTable = $this->resourceConnection->getTableName('ordo_visitor_event');
        $orderTable = $this->resourceConnection->getTableName('sales_order');
        $logTable = $this->resourceConnection->getTableName(self::LOG_TABLE);

        $hasCheckoutStartSinceCreated = sprintf(
            'EXISTS (SELECT 1 FROM %s AS e WHERE e.customer_id = q.customer_id'
                . ' AND e.event_type = \'checkout_start\' AND e.created_at >= q.created_at)',
            $connection->quoteIdentifier($eventTable)
        );
        $notExistsOrderSince = sprintf(
            'NOT EXISTS (SELECT 1 FROM %s AS o WHERE o.customer_id = q.customer_id'
                . ' AND o.created_at > q.created_at)',
            $connection->quoteIdentifier($orderTable)
        );

        $select = $connection->select()
            ->from(['q' => $quoteTable], ['quote_id' => 'q.entity_id', 'customer_id', 'base_subtotal'])
            ->joinLeft(
                ['l' => $logTable],
                'l.quote_id = q.entity_id',
                ['reminders_sent' => new \Zend_Db_Expr('COUNT(l.entity_id)')]
            )
            ->where('q.store_id = ?', $storeId)
            ->where('q.is_active = 1')
            ->where('q.items_count > 0')
            ->where('q.customer_id IS NOT NULL')
            ->where('q.updated_at <= ?', $cutoff);
        // A lower bound as well (index QUOTE_STORE_ID_UPDATED_AT covers store + this range): a
        // store turning the feature on is not sent triggers for carts left months ago, and the
        // scan reads only recent carts instead of every active cart the store ever had.
        $maxAgeDays = $this->config->getCheckoutAbandonmentMaxAgeDays($storeId);
        if ($maxAgeDays > 0) {
            $oldest = date('Y-m-d H:i:s', (int) strtotime("-{$delayMinutes} minutes -{$maxAgeDays} days"));
            $select->where('q.updated_at >= ?', $oldest);
        }
        $select
            // One amount in the store's base currency, like every other amount in Ordo.
            ->where('q.base_subtotal >= ?', $minSubtotal)
            ->where($hasCheckoutStartSinceCreated)
            ->where($notExistsOrderSince)
            ->group('q.entity_id')
            ->having('reminders_sent < ?', $maxReminders)
            // A follow-up reminder waits the same delay after the previous one - the cutoff above
            // is measured from the cart/event itself, which a sent reminder never moves, so without
            // this every extra reminder went out at the very next cron tick.
            ->having('MAX(l.sent_at) IS NULL OR MAX(l.sent_at) <= ?', $cutoff);

        /** @var array<int, CheckoutAbandonedRow> $rows */
        $rows = $connection->fetchAll($select);

        return $rows;
    }
}
