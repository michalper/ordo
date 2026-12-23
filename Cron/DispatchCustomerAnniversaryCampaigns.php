<?php
declare(strict_types=1);

namespace Ordo\Automation\Cron;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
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
 * Finds every enabled campaign's own `customer_anniversary` trigger and, for each one, dispatches
 * it (via CampaignDispatcher::dispatchScheduledTrigger()) for every registered customer whose
 * `customer_dob` or account `created_at` (chosen by the trigger's own `date_source` param) has
 * the same month+day as today.
 *
 * Deliberately not shaped like Cron\DispatchCustomerInactiveCampaigns' cooldown-days claim - a
 * birthday/anniversary is a fixed calendar date, not a rolling threshold, so it can only
 * genuinely recur once a year. ordo_customer_anniversary_trigger_claim is keyed by
 * (customer_id, campaign_id, fired_year) instead, via ReminderLogStore::claim()'s same
 * atomic check-then-insert lock - no cooldown config to tune, "already fired this calendar year"
 * is the whole rule.
 */
class DispatchCustomerAnniversaryCampaigns extends AbstractTriggerRowClaimedDispatchCron
{
    private const string CLAIM_TABLE = 'ordo_customer_anniversary_trigger_claim';
    private const string DATE_SOURCE_DOB = 'dob';
    private const string DATE_SOURCE_REGISTRATION = 'registration';
    private const string DATE_SOURCE_FIRST_ORDER = 'first_order';

    public function __construct(
        private readonly Config $config,
        private readonly ResourceConnection $resourceConnection,
        CampaignTriggerCollectionFactory $campaignTriggerCollectionFactory,
        CampaignDispatcher $campaignDispatcher,
        ReminderLogStore $reminderLogStore,
        CronRunLogger $cronRunLogger,
        RunTimeBudget $runTimeBudget,
        private readonly StoreSettingGroups $storeSettingGroups,
        private readonly CustomerStoreFilter $customerStoreFilter,
        private readonly TimezoneInterface $timezone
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
     * On or off is the only setting here, so there is at most one group.
     *
     * @return list<array{storeIds: list<int>|null, settings: array{}}>
     */
    private function settingGroups(): array
    {
        return $this->storeSettingGroups->group(
            fn (int $storeId): ?array => $this->config->isCustomerAnniversaryTriggerEnabled($storeId) ? [] : null
        );
    }

    protected function triggerEventCode(): string
    {
        return CampaignTriggerInterface::TRIGGER_CUSTOMER_ANNIVERSARY;
    }

    protected function claimTable(): string
    {
        return self::CLAIM_TABLE;
    }

    protected function candidateCustomerIds(CampaignTrigger $trigger): ?array
    {
        $rawDateSource = $trigger->getParams()['date_source'] ?? '';
        $dateSource = is_string($rawDateSource) ? $rawDateSource : '';

        $storeIds = $this->settingGroups()[0]['storeIds'];
        if ($dateSource === self::DATE_SOURCE_FIRST_ORDER) {
            return $this->customerStoreFilter->keep($this->findCustomersWithFirstOrderAnniversaryToday(), $storeIds);
        }

        if ($dateSource !== self::DATE_SOURCE_DOB && $dateSource !== self::DATE_SOURCE_REGISTRATION) {
            return null;
        }

        return $this->customerStoreFilter->keep($this->findCustomersWithAnniversaryToday($dateSource), $storeIds);
    }

    protected function claimMatchConditions(CampaignTrigger $trigger): array
    {
        // Keys must be 'column = ?', not a bare column name - a bare name makes
        // Zend_Db_Select::where()'s quoteInto() a no-op (str_replace('?', ..., $text) with
        // nothing to replace), so the claim check silently degraded to a truthy-column test
        // ("WHERE (campaign_id) AND (fired_year)") that is true for ANY existing row - once any
        // row existed in this claim table, every other (customer, campaign) pair looked already
        // claimed and every dispatch but the first was silently blocked (a real bug this class
        // once had).
        return [
            'campaign_id = ?' => $trigger->getCampaignId(),
            'fired_year = ?' => (int) $this->today()->format('Y'),
        ];
    }

    protected function claimInsertRow(CampaignTrigger $trigger, int $customerId): array
    {
        return [
            'customer_id' => $customerId,
            'campaign_id' => $trigger->getCampaignId(),
            'fired_year' => (int) $this->today()->format('Y'),
        ];
    }

    /**
     * @return int[]
     */
    private function findCustomersWithAnniversaryToday(string $dateSource): array
    {
        // Chosen from a fixed internal enum just above, never from the trigger's own stored
        // string directly - this becomes a raw SQL column name below.
        $dateColumn = $dateSource === self::DATE_SOURCE_DOB ? 'dob' : 'created_at';

        $connection = $this->resourceConnection->getConnection();
        $customerTable = $this->resourceConnection->getTableName('customer_entity');

        $today = $this->today();
        $select = $connection->select()
            ->from($customerTable, ['entity_id'])
            ->where("{$dateColumn} IS NOT NULL")
            ->where("MONTH({$dateColumn}) = ?", (int) $today->format('n'))
            ->where("DAY({$dateColumn}) IN (?)", $this->anniversaryDaysFor($today))
            // An anniversary is at least a year old - without this, a customer who registered
            // earlier today (before this 05:00 cron) got a "happy anniversary" on day zero.
            ->where("YEAR({$dateColumn}) < ?", (int) $today->format('Y'));

        /** @var array<int, int|string> $customerIds */
        $customerIds = $connection->fetchCol($select);

        return array_map(static fn (int|string $id): int => (int) $id, $customerIds);
    }

    /**
     * A customer's "first order" has no single column to read a date off (unlike dob/
     * registration, both plain customer_entity columns) - the same MIN(created_at)-per-customer
     * subselect shape CohortRetention\Grid\Collection::buildCohortSelect() already establishes
     * for "this customer's own first order", wrapped in an outer month/day filter instead of that
     * class's own cohort-bucketing. A guest order (customer_id IS NULL) never contributes a first-
     * order date here, same reasoning CohortRetention's own buildCohortSelect() excludes guests.
     *
     * @return int[]
     */
    private function findCustomersWithFirstOrderAnniversaryToday(): array
    {
        $connection = $this->resourceConnection->getConnection();
        $orderTable = $this->resourceConnection->getTableName('sales_order');

        $firstOrders = $connection->select()
            ->from($orderTable, [
                'customer_id',
                'first_order_at' => new \Zend_Db_Expr('MIN(created_at)'),
            ])
            ->where('customer_id IS NOT NULL')
            ->group('customer_id');

        $today = $this->today();
        $select = $connection->select()
            ->from(['fo' => new \Zend_Db_Expr('(' . $firstOrders->assemble() . ')')], ['customer_id'])
            ->where('MONTH(fo.first_order_at) = ?', (int) $today->format('n'))
            ->where('DAY(fo.first_order_at) IN (?)', $this->anniversaryDaysFor($today))
            ->where('YEAR(fo.first_order_at) < ?', (int) $today->format('Y'));

        /** @var array<int, int|string> $customerIds */
        $customerIds = $connection->fetchCol($select);

        return array_map(static fn (int|string $id): int => (int) $id, $customerIds);
    }

    /**
     * The days of the current month whose anniversary falls today: today's own day, plus Feb 29
     * on Feb 28 of a non-leap year - otherwise a Feb 29 birthday/registration/first order would
     * only ever be celebrated once every four years.
     *
     * @return int[]
     */
    public function anniversaryDaysFor(\DateTimeImmutable $today): array
    {
        $days = [(int) $today->format('j')];
        if ($today->format('m-d') === '02-28' && $today->format('L') === '0') {
            $days[] = 29;
        }

        return $days;
    }

    /**
     * The shop's own day, not the UTC one: in America the UTC day changes in the evening, while
     * this cron still runs, so the message went out the evening before. Overridable so a test can
     * run the cron as of a fixed date (e.g. Feb 28 of a non-leap year).
     */
    protected function today(): \DateTimeImmutable
    {
        return \DateTimeImmutable::createFromInterface($this->timezone->date());
    }
}
