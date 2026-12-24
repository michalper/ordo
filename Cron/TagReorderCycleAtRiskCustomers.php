<?php
declare(strict_types=1);

namespace Ordo\Automation\Cron;

use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\Cron\CronRunLogger;
use Ordo\Automation\Model\Cron\StoreSettingGroups;
use Ordo\Automation\Model\Cron\StoreTagSync;
use Ordo\Automation\Model\ReorderCycle\ReorderCycleDriftCalculator;

/**
 * Nightly pass tagging customers whose reorder-cycle drift ratio (ReorderCycleDriftCalculator)
 * has reached the configured threshold — same "pure data classification, a separate cron does
 * the emailing" split as TagInactiveCustomers/SendWinBackEmails. Cron\SendSalesRepDigest reads
 * this tag the same way it already reads TagInactiveCustomers::TAG_INACTIVE.
 */
class TagReorderCycleAtRiskCustomers
{
    public const string TAG_REORDER_AT_RISK = 'reorder_cycle_at_risk';

    public function __construct(
        private readonly Config $config,
        private readonly ReorderCycleDriftCalculator $driftCalculator,
        private readonly StoreTagSync $storeTagSync,
        private readonly CronRunLogger $cronRunLogger,
        private readonly StoreSettingGroups $storeSettingGroups
    ) {
    }

    public function execute(): void
    {
        $groups = $this->storeSettingGroups->group(
            fn (int $storeId): ?array => $this->config->isReorderReminderEnabled($storeId)
                ? [
                    'threshold' => $this->config->getReorderAtRiskDriftRatio($storeId),
                    'maxAgeDays' => $this->config->getReorderMaxAgeDays($storeId),
                ]
                : null
        );
        if ($groups === []) {
            return;
        }

        // Anyone previously tagged whose drift ratio has since dropped back below the threshold
        // (they ordered again, or the cycle was recalculated), or whose order is so overdue that
        // reminders have stopped too, is no longer at risk - StoreTagSync clears the tag so a
        // future drift can flag them fresh.
        $result = $this->storeTagSync->sync(
            $groups,
            fn (array $settings): array => $this->driftCalculator->getAtRiskCustomerIds(
                $settings['threshold'],
                $settings['maxAgeDays']
            ),
            self::TAG_REORDER_AT_RISK
        );

        $this->cronRunLogger->logSummary(sprintf(
            'tagged %d customers as reorder-cycle-at-risk, cleared %d',
            $result['tagged'],
            count($result['untagged'])
        ));
    }
}
