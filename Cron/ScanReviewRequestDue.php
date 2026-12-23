<?php
declare(strict_types=1);

namespace Ordo\Automation\Cron;

use Magento\Framework\App\ResourceConnection;
use Ordo\Automation\Api\Data\CampaignTriggerInterface;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\CampaignDispatcher;
use Ordo\Automation\Model\Cron\CronRunLogger;
use Ordo\Automation\Model\Cron\ReminderLogStore;
use Ordo\Automation\Model\Cron\RunTimeBudget;
use Ordo\Automation\Model\Cron\StoreSettingGroups;

/**
 * Finds registered customers' completed orders (`sales_order.status = 'complete'`, `customer_id`
 * set - a guest order has no campaign target, same scoping SendBrowseAbandonmentReminders
 * already applies) that turned `review_request_delay_days` old and haven't already had a
 * `review_request_due` trigger dispatched for them (`ordo_review_request_log`, one row per order,
 * unique on order_id), then dispatches that trigger - a store wires whatever action it wants
 * (send_email/generate_coupon/add_points/...) onto it via the campaign builder, same
 * dispatch-a-trigger-with-no-built-in-action shape as browse_abandoned.
 *
 * Deliberately does not check Magento's own `review`/`review_detail` tables for whether the
 * customer already reviewed something from this order - dispatches once per completed order,
 * unconditionally, same "one entity, one dedup key" simplicity every other reminder cron in this
 * module uses. A store that wants to skip customers who already reviewed can do so with a
 * campaign condition on top of this trigger.
 *
 * @phpstan-type ReviewRequestDueRow array{order_id: int|string, customer_id: int|string}
 */
class ScanReviewRequestDue
{
    private const string LOG_TABLE = 'ordo_review_request_log';

    /**
     * Per-run time budget. Orders not reached aren't claimed and are due again on the next run.
     */
    private const int RUN_SECONDS = 240;

    public function __construct(
        private readonly Config $config,
        private readonly ResourceConnection $resourceConnection,
        private readonly CampaignDispatcher $campaignDispatcher,
        private readonly CronRunLogger $cronRunLogger,
        private readonly ReminderLogStore $reminderLogStore,
        private readonly RunTimeBudget $runTimeBudget,
        private readonly StoreSettingGroups $storeSettingGroups
    ) {
    }

    public function execute(): void
    {
        // No campaign uses the trigger: nothing would happen for any order, so don't claim them
        // either. Claiming costs ~5 ms per order - ~90 s for the ~19k orders the first run after
        // switching the feature on finds in its window on the 50k-customer test store.
        if (!$this->campaignDispatcher->hasCampaignsForTrigger(CampaignTriggerInterface::TRIGGER_REVIEW_REQUEST_DUE)) {
            return;
        }

        $groups = $this->storeSettingGroups->group(
            fn (int $storeId): ?array => $this->config->isReviewRequestEnabled($storeId) ? [
                'delayDays' => $this->config->getReviewRequestDelayDays($storeId),
                'maxAgeDays' => $this->config->getReviewRequestMaxAgeDays($storeId),
            ] : null
        );
        if ($groups === []) {
            return;
        }

        $rows = [];
        foreach ($groups as $group) {
            $rows[] = $this->fetchDueRows(
                $group['settings']['delayDays'],
                $group['settings']['maxAgeDays'],
                $group['storeIds']
            );
        }

        $this->dispatchRows(array_merge(...$rows));
    }

    /**
     * @param list<int>|null $storeIds null for every store view
     * @return array<int, ReviewRequestDueRow>
     */
    private function fetchDueRows(int $delayDays, int $maxAgeDays, ?array $storeIds): array
    {
        $cutoff = date('Y-m-d H:i:s', (int) strtotime("-{$delayDays} days"));

        $connection = $this->resourceConnection->getConnection();
        $orderTable = $this->resourceConnection->getTableName('sales_order');
        $logTable = $this->resourceConnection->getTableName(self::LOG_TABLE);

        $select = $connection->select()
            ->from(['o' => $orderTable], ['order_id' => 'o.entity_id', 'customer_id' => 'o.customer_id'])
            ->joinLeft(['l' => $logTable], 'l.order_id = o.entity_id', [])
            ->where('o.status = ?', 'complete')
            ->where('o.customer_id IS NOT NULL')
            ->where('o.created_at <= ?', $cutoff)
            ->where('l.entity_id IS NULL');
        if ($maxAgeDays > 0) {
            // Orders that became due long ago (e.g. the whole history, the first time the
            // feature is switched on) are left alone.
            $oldestDue = date('Y-m-d H:i:s', (int) strtotime('-' . ($delayDays + $maxAgeDays) . ' days'));
            $select->where('o.created_at >= ?', $oldestDue);
        }

        if ($storeIds !== null) {
            $select->where('o.store_id IN (?)', $storeIds);
        }

        /** @var array<int, ReviewRequestDueRow> $rows */
        $rows = $connection->fetchAll($select);

        return $rows;
    }

    /**
     * @param array<int, ReviewRequestDueRow> $rows
     */
    private function dispatchRows(array $rows): void
    {
        $deadline = $this->runTimeBudget->deadline(self::RUN_SECONDS);

        $dispatched = 0;
        $outOfTime = false;
        foreach ($rows as $row) {
            if ($this->runTimeBudget->isPast($deadline)) {
                $outOfTime = true;
                break;
            }

            $orderId = (int) $row['order_id'];
            $customerId = (int) $row['customer_id'];

            try {
                // Claim (log) BEFORE dispatching, not after - a crash between a successful
                // dispatch and the log write must never cause a duplicate trigger on the next
                // tick. If the dispatch itself then fails, the claim is rolled back so this order
                // is retried next run. claim() (not a plain insert()) re-checks "already logged
                // for this order" atomically - two overlapping runs can both pass the select's
                // l.entity_id IS NULL filter before either inserts, so the select alone is only a
                // pre-filter, not the actual guard against a double-dispatch.
                $claimed = $this->reminderLogStore->claimAndRun(
                    self::LOG_TABLE,
                    ['order_id = ?' => $orderId],
                    [
                        'order_id' => $orderId,
                        'customer_id' => $customerId,
                        'dispatched_at' => date('Y-m-d H:i:s'),
                    ],
                    function () use ($customerId, $orderId): void {
                        $this->campaignDispatcher->dispatch(CampaignTriggerInterface::TRIGGER_REVIEW_REQUEST_DUE, [
                            'customer_id' => $customerId,
                            'order_id' => $orderId,
                        ]);
                    }
                );
            } catch (\Throwable $e) {
                $this->cronRunLogger->logFailure(
                    sprintf('dispatch review_request_due trigger for order #%d', $orderId),
                    $e
                );
                continue;
            }

            if ($claimed) {
                $dispatched++;
            }
        }

        $this->cronRunLogger->logSummary(sprintf(
            $outOfTime
                ? 'dispatched %d review request triggers, continuing next run'
                : 'dispatched %d review request triggers',
            $dispatched
        ));
    }
}
