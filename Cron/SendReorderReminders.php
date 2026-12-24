<?php
declare(strict_types=1);

namespace Ordo\Automation\Cron;

use Magento\Customer\Api\Data\CustomerInterface;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\ConsentManager;
use Ordo\Automation\Model\ConsentTopic;
use Ordo\Automation\Model\Cron\CronRunLogger;
use Ordo\Automation\Model\Cron\CustomerStoreFilter;
use Ordo\Automation\Model\Cron\ReminderEmailSender;
use Ordo\Automation\Model\Cron\ReminderLogStore;
use Ordo\Automation\Model\Cron\RunTimeBudget;
use Ordo\Automation\Model\Cron\StoreSettingGroups;
use Ordo\Automation\Model\CustomerMapBuilder;
use Ordo\Automation\Model\CustomerStoreResolver;
use Ordo\Automation\Model\ReorderCycle;
use Ordo\Automation\Model\ReorderCycle\ReorderReminderTemplateVars;
use Ordo\Automation\Model\ResourceModel\ReorderCycle\CollectionFactory as ReorderCycleCollectionFactory;
use Ordo\Automation\Model\SalesRepEmailContext;
use Ordo\Automation\Model\TriggerOutcomeLogger;

/**
 * Reads reorder cycles calculated by CalculateReorderCycle and, for the ones whose
 * predicted next-order date has arrived, sends a reminder email to the customer.
 * Each cycle is reminded once per predicted date: once reminded, it waits for the customer's next
 * order (which moves the predicted date) - see ReorderCycle\Collection::addNotRemindedSinceLastOrderFilter().
 */
class SendReorderReminders extends AbstractBatchClaimedReminderCron
{
    private const string XML_PATH_EMAIL_TEMPLATE = 'ordo_reorder_reminder';
    private const string REMINDER_LOG_TABLE = 'ordo_reorder_reminder_log';

    public function __construct(
        Config $config,
        private readonly ReorderCycleCollectionFactory $reorderCycleCollectionFactory,
        CustomerMapBuilder $customerMapBuilder,
        ReminderEmailSender $emailSender,
        ReminderLogStore $reminderLogStore,
        SalesRepEmailContext $salesRepEmailContext,
        ConsentManager $consentManager,
        TriggerOutcomeLogger $triggerOutcomeLogger,
        CronRunLogger $cronRunLogger,
        CustomerStoreResolver $customerStoreResolver,
        private readonly ReorderReminderTemplateVars $templateVars,
        RunTimeBudget $runTimeBudget,
        private readonly StoreSettingGroups $storeSettingGroups,
        private readonly CustomerStoreFilter $customerStoreFilter
    ) {
        parent::__construct(
            $config,
            $customerMapBuilder,
            $emailSender,
            $reminderLogStore,
            $salesRepEmailContext,
            $consentManager,
            $triggerOutcomeLogger,
            $cronRunLogger,
            $customerStoreResolver,
            $runTimeBudget
        );
    }

    protected function isEnabled(): bool
    {
        return $this->settingGroups() !== [];
    }

    /**
     * @return list<array{storeIds: list<int>|null, settings: array{leadDays: int, maxAgeDays: int}}>
     */
    private function settingGroups(): array
    {
        return $this->storeSettingGroups->group(
            fn (int $storeId): ?array => $this->config->isReorderReminderEnabled($storeId)
                ? [
                    'leadDays' => $this->config->getReorderLeadDays($storeId),
                    'maxAgeDays' => $this->config->getReorderMaxAgeDays($storeId),
                ]
                : null
        );
    }

    protected function reminderLogTable(): string
    {
        return self::REMINDER_LOG_TABLE;
    }

    protected function emailTemplatePath(): string
    {
        return self::XML_PATH_EMAIL_TEMPLATE;
    }

    protected function consentTopic(): ConsentTopic
    {
        // AccountUpdates, not Promotional - a reorder reminder is about the customer's own
        // purchase pattern, see ConsentTopic::AccountUpdates's own docblock.
        return ConsentTopic::AccountUpdates;
    }

    protected function triggerOutcomeCode(): string
    {
        return TriggerOutcomeLogger::TRIGGER_REORDER_REMINDER;
    }

    protected function reminderLabel(): string
    {
        return 'reorder reminder';
    }

    protected function rowNoun(): string
    {
        return 'cycle';
    }

    protected function logIdColumn(): string
    {
        return 'reorder_cycle_id';
    }

    protected function logStaticConditions(): array
    {
        return ['DATE(sent_at) = ?' => date('Y-m-d')];
    }

    protected function fetchDueRows(): array
    {
        $rows = [];
        foreach ($this->settingGroups() as ['storeIds' => $storeIds, 'settings' => $settings]) {
            ['leadDays' => $leadDays, 'maxAgeDays' => $maxAgeDays] = $settings;
            $collection = $this->reorderCycleCollectionFactory->create();
            $collection->addDueTodayFilter(date('Y-m-d', (int) strtotime("+{$leadDays} days")));
            if ($maxAgeDays > 0) {
                $collection->addExpectedSinceFilter(date('Y-m-d', (int) strtotime("-{$maxAgeDays} days")));
            }
            $collection->addNotRemindedSinceLastOrderFilter();
            $this->customerStoreFilter->apply($collection->getSelect(), 'main_table.customer_id', $storeIds);

            foreach ($collection as $cycle) {
                /** @var ReorderCycle $cycle */
                $rows[] = [
                    'id' => (int) $cycle->getEntityId(),
                    'customerId' => (int) $cycle->getCustomerId(),
                    'row' => $cycle,
                ];
            }
        }

        return $rows;
    }

    protected function reminderLogMatchConditions(int $rowId): array
    {
        return [
            'reorder_cycle_id = ?' => $rowId,
            'DATE(sent_at) = ?' => date('Y-m-d'),
        ];
    }

    protected function buildReminderLogRow(int $rowId): array
    {
        return [
            'reorder_cycle_id' => $rowId,
            'sent_at' => date('Y-m-d H:i:s'),
        ];
    }

    protected function buildTemplateVars(object $row, CustomerInterface $customer): array
    {
        /** @var ReorderCycle $row */
        return $this->templateVars->build($row, $customer);
    }
}
