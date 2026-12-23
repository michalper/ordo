<?php
declare(strict_types=1);

namespace Ordo\Automation\Cron;

use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\ChurnRisk\ChurnRiskCalculator;
use Ordo\Automation\Model\Cron\CronRunLogger;
use Ordo\Automation\Model\Cron\StoreSettingGroups;
use Ordo\Automation\Model\Cron\StoreTagSync;

/**
 * Nightly pass tagging customers whose churn-risk ratio (ChurnRiskCalculator - elapsed days
 * since last order, divided by their own median order interval) has reached the configured
 * "at risk" threshold - mirrors Cron\TagReorderCycleAtRiskCustomers's exact add-then-clear-on-
 * recovery shape, generalized the same way Model\Campaign\Condition\ChurnRiskAtLeast already
 * generalizes ReorderCycleAtRisk to every customer with at least 2 orders, not just customers
 * with an already-detected, SKU-specific reorder cycle. Cron\SendSalesRepDigest reads this tag
 * the same way it already reads TagReorderCycleAtRiskCustomers::TAG_REORDER_AT_RISK.
 */
class TagChurnRiskCustomers
{
    public const string TAG_CHURN_RISK = 'churn_risk';

    public function __construct(
        private readonly Config $config,
        private readonly ChurnRiskCalculator $churnRiskCalculator,
        private readonly StoreTagSync $storeTagSync,
        private readonly CronRunLogger $cronRunLogger,
        private readonly StoreSettingGroups $storeSettingGroups
    ) {
    }

    public function execute(): void
    {
        $groups = $this->storeSettingGroups->group(
            fn (int $storeId): ?array => $this->config->isChurnRiskDigestEnabled($storeId)
                ? ['threshold' => $this->config->getChurnRiskAtRiskRatio($storeId)]
                : null
        );
        if ($groups === []) {
            return;
        }

        $ratios = $this->churnRiskCalculator->getChurnRiskRatiosForAllCustomers();

        // Anyone previously tagged whose ratio has since dropped back below the threshold (they
        // ordered again) is no longer at risk - StoreTagSync clears the tag so a future
        // drift can flag them fresh.
        $result = $this->storeTagSync->sync(
            $groups,
            static fn (array $settings): array => array_keys(
                array_filter($ratios, static fn (float $ratio): bool => $ratio >= $settings['threshold'])
            ),
            self::TAG_CHURN_RISK
        );

        $this->cronRunLogger->logSummary(
            sprintf('tagged %d customers as churn-risk, cleared %d', $result['tagged'], count($result['untagged']))
        );
    }
}
