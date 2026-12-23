<?php
declare(strict_types=1);

namespace Ordo\Automation\Cron;

use Magento\Framework\App\ResourceConnection;
use Ordo\Automation\Api\Data\CampaignTriggerInterface;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\CampaignDispatcher;
use Ordo\Automation\Model\Cron\CronRunLogger;
use Ordo\Automation\Model\Cron\CustomerStoreFilter;
use Ordo\Automation\Model\Cron\ReminderLogStore;
use Ordo\Automation\Model\Cron\StoreSettingGroups;
use Ordo\Automation\Model\LoyaltyPointsManager;
use Ordo\Automation\Model\Queue\CampaignDispatchPublisher;

/**
 * `Cron\ExpireLoyaltyPoints` silently ages out old earn rows with zero customer-facing notice
 * beforehand - the one standard loyalty-program retention lever ("you're about to lose points,
 * come spend them") this module's points feature didn't have, despite every *other* "something
 * is about to expire" signal in this codebase (offer expiry, credit limit, wishlist/cart/browse
 * abandonment) already following the same scan->claim->dispatch shape. This closes that gap.
 *
 * Same shape as `Cron\ScanReviewRequestDue` (not one of the shared abstract bases - see that
 * class's own docblock reference to docs/adr/0065 for why a structurally similar but not
 * identical cron is deliberately left out of those abstractions rather than forced into one):
 * dispatches at most once per `ordo_loyalty_points_ledger` earn row, claimed by that row's own
 * `entity_id` in `ordo_loyalty_points_expiring_reminder_log`.
 *
 * A row is "due" once its age falls inside the warning window: not yet old enough for
 * `LoyaltyPointsManager::expireOldEarnedPoints($expiryDays)` to have expired it
 * (`created_at > now - expiryDays days`), but within `warningDays` of that cutoff
 * (`created_at <= now - (expiryDays - warningDays) days`). Deliberately does NOT check the
 * customer's current balance the way `expireOldEarnedPoints()` itself caps expiry at it - this is
 * the same simpler, documented FIFO approximation ADR 0044 already accepts for the expiry side
 * itself (a row whose points were already spent via a later redemption may still trigger a
 * warning here, same as it may still get "expired" - zero actual points at that point - by the
 * other cron). `at_risk_points` in the dispatched context is this ONE row's own `points_delta`,
 * not a per-customer total across every row currently in the warning window - a customer with
 * more than one row due in the same scan dispatches once per row, same reasoning
 * `TRIGGER_WISHLIST_ABANDONED` dispatches once per wishlist item rather than once per customer.
 *
 * @phpstan-type LoyaltyPointsExpiringRow array{
 *     ledger_id: int|string,
 *     customer_id: int|string,
 *     points_delta: int|string
 * }
 */
class SendLoyaltyPointsExpiringReminders
{
    private const string LOG_TABLE = 'ordo_loyalty_points_expiring_reminder_log';

    public function __construct(
        private readonly Config $config,
        private readonly ResourceConnection $resourceConnection,
        private readonly CampaignDispatcher $campaignDispatcher,
        private readonly CronRunLogger $cronRunLogger,
        private readonly ReminderLogStore $reminderLogStore,
        private readonly CampaignDispatchPublisher $publisher,
        private readonly StoreSettingGroups $storeSettingGroups,
        private readonly CustomerStoreFilter $customerStoreFilter
    ) {
    }

    public function execute(): void
    {
        $groups = $this->storeSettingGroups->group($this->storeSettings(...));
        if ($groups === []) {
            return;
        }

        // With no campaign listening, a claim would only use up the warning (docs/adr/0135).
        if (!$this->campaignDispatcher->hasCampaignsForTrigger(
            CampaignTriggerInterface::TRIGGER_LOYALTY_POINTS_EXPIRING
        )) {
            return;
        }

        $queued = 0;
        foreach ($groups as $group) {
            $rows = $this->fetchDueRows(
                $group['settings']['expiryDays'],
                $group['settings']['warningDays'],
                $group['storeIds']
            );
            foreach (array_chunk($rows, CampaignDispatchPublisher::BATCH_SIZE) as $chunk) {
                $queued += $this->claimAndPublish($chunk);
            }
        }

        $this->cronRunLogger->logSummary(sprintf('queued %d loyalty points expiring triggers', $queued));
    }

    /**
     * @return array{expiryDays: int, warningDays: int}|null null when the store view sends no warnings
     */
    private function storeSettings(int $storeId): ?array
    {
        $expiryDays = $this->config->getLoyaltyPointsExpiryDays($storeId);
        $warningDays = $this->config->getLoyaltyPointsExpiryWarningDays($storeId);

        return $this->config->isLoyaltyPointsEnabled($storeId) && $expiryDays > 0 && $warningDays > 0
            ? ['expiryDays' => $expiryDays, 'warningDays' => $warningDays]
            : null;
    }

    /**
     * @param list<int>|null $storeIds null for every store view
     * @return array<int, LoyaltyPointsExpiringRow>
     */
    private function fetchDueRows(int $expiryDays, int $warningDays, ?array $storeIds): array
    {
        $expiryCutoff = date('Y-m-d H:i:s', (int) strtotime("-{$expiryDays} days"));
        $warningCutoff = date('Y-m-d H:i:s', (int) strtotime('-' . ($expiryDays - $warningDays) . ' days'));

        $connection = $this->resourceConnection->getConnection();
        $ledgerTable = $this->resourceConnection->getTableName('ordo_loyalty_points_ledger');
        $logTable = $this->resourceConnection->getTableName(self::LOG_TABLE);

        $select = $connection->select()
            ->from(['l' => $ledgerTable], ['ledger_id' => 'l.entity_id', 'l.customer_id', 'l.points_delta'])
            ->joinLeft(['r' => $logTable], 'r.ledger_id = l.entity_id', [])
            ->where('l.type = ?', LoyaltyPointsManager::TYPE_EARN)
            ->where('l.expired_at IS NULL')
            ->where('l.created_at > ?', $expiryCutoff)
            ->where('l.created_at <= ?', $warningCutoff)
            ->where('r.entity_id IS NULL');
        $this->customerStoreFilter->apply($select, 'l.customer_id', $storeIds);

        /** @var array<int, LoyaltyPointsExpiringRow> $rows */
        $rows = $connection->fetchAll($select);

        return $rows;
    }

    /**
     * Claims before publishing, so a ledger row is never warned about twice; when publishing fails
     * the claims are given back and the next run tries again. claim() re-checks under a lock - the
     * select's own r.entity_id IS NULL filter is only a pre-filter for two overlapping runs.
     *
     * @param LoyaltyPointsExpiringRow[] $rows
     * @return int how many rows were queued
     */
    private function claimAndPublish(array $rows): int
    {
        $contexts = [];
        foreach ($rows as $row) {
            $ledgerId = (int) $row['ledger_id'];
            $customerId = (int) $row['customer_id'];
            $claimed = $this->reminderLogStore->claim(
                self::LOG_TABLE,
                ['ledger_id = ?' => $ledgerId],
                [
                    'ledger_id' => $ledgerId,
                    'customer_id' => $customerId,
                    'dispatched_at' => date('Y-m-d H:i:s'),
                ]
            );
            if ($claimed) {
                $contexts[$ledgerId] = [
                    'customer_id' => $customerId,
                    'at_risk_points' => (int) $row['points_delta'],
                ];
            }
        }

        if ($contexts === []) {
            return 0;
        }

        try {
            $this->publisher->publishMany(
                CampaignTriggerInterface::TRIGGER_LOYALTY_POINTS_EXPIRING,
                array_values($contexts)
            );
        } catch (\Throwable $e) {
            $this->resourceConnection->getConnection()->delete(
                $this->resourceConnection->getTableName(self::LOG_TABLE),
                ['ledger_id IN (?)' => array_keys($contexts)]
            );
            $this->cronRunLogger->logFailure(
                sprintf('queue %d loyalty points expiring triggers', count($contexts)),
                $e
            );

            return 0;
        }

        return count($contexts);
    }
}
