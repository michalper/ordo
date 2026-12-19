<?php
declare(strict_types=1);

namespace Ordo\Automation\Cron;

use Ordo\Automation\Model\CohortRetention\CohortRetentionTableBuilder;
use Ordo\Automation\Model\Cron\CronRunLogger;

/**
 * Nightly rebuild of the Cohort Retention report rows (ordo_cohort_retention). No enable flag:
 * pure report data maintenance with no customer-visible side effect, same as
 * Cron\RecomputeRfmScores.
 */
class RecomputeCohortRetention
{
    public function __construct(
        private readonly CohortRetentionTableBuilder $tableBuilder,
        private readonly CronRunLogger $cronRunLogger
    ) {
    }

    public function execute(): void
    {
        $rows = $this->tableBuilder->rebuild();

        $this->cronRunLogger->logSummary(sprintf('rebuilt %d cohort retention row(s)', $rows));
    }
}
