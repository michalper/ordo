<?php
declare(strict_types=1);

namespace Ordo\Automation\Cron;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;
use Ordo\Automation\Api\Data\CampaignTriggerInterface;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\CampaignDispatcher;
use Ordo\Automation\Model\CampaignTrigger;
use Ordo\Automation\Model\Cron\CronRunLogger;
use Ordo\Automation\Model\Cron\CustomerStoreFilter;
use Ordo\Automation\Model\Cron\ReminderLogStore;
use Ordo\Automation\Model\Cron\RunTimeBudget;
use Ordo\Automation\Model\Cron\StoreSettingGroups;
use Ordo\Automation\Model\ResourceModel\Campaign\Trigger\CollectionFactory as CampaignTriggerCollectionFactory;

/**
 * Finds every enabled campaign's own `customer_inactive` trigger and, for each one, dispatches
 * it (via CampaignDispatcher::dispatchScheduledTrigger() - a specific campaign_id, not the
 * generic dispatch() that fans out to every campaign listening for an event name) for every
 * registered customer whose most recent non-canceled order - or registration, if they never
 * ordered - is older than that trigger's own `days` param.
 *
 * Unlike the already-existing Cron\TagInactiveCustomers/SendWinBackEmails (a single, fixed-
 * threshold, non-composable win-back email), this is a real campaign trigger: a store can build
 * several differently-shaped win-back campaigns at different inactivity windows (e.g. a 30-day
 * nudge and a separate 90-day "we miss you" with a bigger incentive), each condition/action chain
 * fully composable in the Flow builder - see docs/adr/0030. The two features are independent and
 * can both be enabled at once; this one does not read or write Cron\TagInactiveCustomers' own
 * "inactive" tag at all, it re-derives inactivity directly from sales_order per trigger, since
 * each trigger can have a different `days` threshold the shared tag can't represent.
 *
 * ordo_customer_inactive_trigger_claim is a plain append-only log, not a one-dispatch-per-
 * customer-ever claim (unlike ordo_review_request_log) - a customer can leave and re-enter
 * inactivity more than once. A trigger fires once per inactivity spell: the candidate scan skips
 * a customer whose last fire for this campaign is not older than their last activity (they have
 * not ordered since). Once they order again and go inactive once more, it may re-fire, but only
 * after Config::getCustomerInactiveRefireCooldownDays() has also passed since that pair last
 * fired - that cooldown is the claim's own match, re-checked atomically by claim().
 */
class DispatchCustomerInactiveCampaigns extends AbstractTriggerRowClaimedDispatchCron
{
    private const string CLAIM_TABLE = 'ordo_customer_inactive_trigger_claim';

    public function __construct(
        private readonly Config $config,
        private readonly ResourceConnection $resourceConnection,
        CampaignTriggerCollectionFactory $campaignTriggerCollectionFactory,
        CampaignDispatcher $campaignDispatcher,
        ReminderLogStore $reminderLogStore,
        CronRunLogger $cronRunLogger,
        RunTimeBudget $runTimeBudget,
        private readonly StoreSettingGroups $storeSettingGroups,
        private readonly CustomerStoreFilter $customerStoreFilter
    ) {
        parent::__construct(
            $campaignTriggerCollectionFactory,
            $campaignDispatcher,
            $reminderLogStore,
            $cronRunLogger,
            $runTimeBudget
        );
    }

    protected function isEnabled(): bool
    {
        return $this->settingGroups() !== [];
    }

    /**
     * @return list<array{storeIds: list<int>|null, settings: array{cooldownDays: int}}>
     */
    private function settingGroups(): array
    {
        return $this->storeSettingGroups->group(
            fn (int $storeId): ?array => $this->config->isCustomerInactiveTriggerEnabled($storeId)
                ? ['cooldownDays' => $this->config->getCustomerInactiveRefireCooldownDays($storeId)]
                : null
        );
    }

    protected function triggerEventCode(): string
    {
        return CampaignTriggerInterface::TRIGGER_CUSTOMER_INACTIVE;
    }

    protected function claimTable(): string
    {
        return self::CLAIM_TABLE;
    }

    protected function candidateCustomerIds(CampaignTrigger $trigger): ?array
    {
        $days = (int) ($trigger->getParams()['days'] ?? 0);
        if ($days <= 0) {
            return null;
        }

        $customerIds = [];
        foreach ($this->settingGroups() as ['storeIds' => $storeIds, 'settings' => $settings]) {
            $customerIds[] = $this->findInactiveCustomerIds(
                $days,
                $trigger->getCampaignId(),
                $settings['cooldownDays'],
                $storeIds
            );
        }

        return array_merge(...$customerIds);
    }

    protected function claimMatchConditions(CampaignTrigger $trigger): array
    {
        // The claim has no customer to read a store view from. The candidate query has already applied
        // each store view's own cooldown; the shortest one is enough to stop two overlapping runs.
        $cooldownDays = min([PHP_INT_MAX, ...array_map(
            static fn (array $group): int => $group['settings']['cooldownDays'],
            $this->settingGroups()
        )]);
        $cooldownCutoff = date('Y-m-d H:i:s', (int) strtotime("-{$cooldownDays} days"));

        return [
            'campaign_id = ?' => $trigger->getCampaignId(),
            'fired_at >= ?' => $cooldownCutoff,
        ];
    }

    protected function claimInsertRow(CampaignTrigger $trigger, int $customerId): array
    {
        // fired_at is set explicitly here (rather than left to the column's own
        // CURRENT_TIMESTAMP default) so it's part of the claim row - this table is a plain
        // append-only log, not a one-row-ever claim (a customer can leave and re-enter
        // inactivity more than once, see this class's own docblock), so on a genuine dispatch
        // failure, rolling back via deleteMatching() must match only the one row this claim()
        // call just inserted, not every historical fired_at for this same (customer_id,
        // campaign_id) pair - which an omitted fired_at would do, silently wiping this
        // customer's whole cooldown history on a single transient failure. Same explicit-value
        // pattern DispatchCustomerAnniversaryCampaigns already uses for its own fired_year.
        return [
            'customer_id' => $customerId,
            'campaign_id' => $trigger->getCampaignId(),
            'fired_at' => date('Y-m-d H:i:s'),
        ];
    }

    /**
     * Same "most recent order, or registration if they never ordered, older than the cutoff"
     * shape as Cron\TagInactiveCustomers' own query - deliberately not reused as a shared helper
     * since that cron's own cutoff is one fixed global config value, while this one needs a
     * different cutoff per trigger (each campaign's own `days` param).
     *
     * Also drops customers this campaign already fired for during the current inactivity spell
     * (last fire at or after their last order, or registration if they never ordered).
     *
     * @param list<int>|null $storeIds
     * @return int[]
     */
    private function findInactiveCustomerIds(int $days, int $campaignId, int $cooldownDays, ?array $storeIds): array
    {
        $cutoff = date('Y-m-d H:i:s', (int) strtotime("-{$days} days"));

        $connection = $this->resourceConnection->getConnection();
        $customerTable = $this->resourceConnection->getTableName('customer_entity');
        $orderTable = $this->resourceConnection->getTableName('sales_order');
        $claimTable = $this->resourceConnection->getTableName(self::CLAIM_TABLE);

        /** @var Select $select joinLeft() is documented to return the parent class */
        $select = $connection->select()
            ->from(['c' => $customerTable], ['entity_id', 'registered_at' => 'created_at'])
            ->joinLeft(
                ['o' => $orderTable],
                'o.customer_id = c.entity_id AND o.state != \'canceled\'',
                ['last_order_at' => new \Zend_Db_Expr('MAX(o.created_at)')]
            )
            ->joinLeft(
                ['cl' => $claimTable],
                $connection->quoteInto('cl.customer_id = c.entity_id AND cl.campaign_id = ?', $campaignId),
                ['last_fired_at' => new \Zend_Db_Expr('MAX(cl.fired_at)')]
            )
            ->where('c.created_at <= ?', $cutoff)
            ->group('c.entity_id')
            ->having('last_order_at IS NULL OR last_order_at <= ?', $cutoff)
            ->having('last_fired_at IS NULL OR last_fired_at < COALESCE(last_order_at, registered_at)')
            ->having(
                'last_fired_at IS NULL OR last_fired_at < ?',
                date('Y-m-d H:i:s', (int) strtotime("-{$cooldownDays} days"))
            );
        $this->customerStoreFilter->apply($select, 'c.entity_id', $storeIds);

        /** @var array<int, int|string> $customerIds */
        $customerIds = $connection->fetchCol($select);

        return array_map(static fn (int|string $id): int => (int) $id, $customerIds);
    }
}
