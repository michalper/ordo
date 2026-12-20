<?php
declare(strict_types=1);

namespace Ordo\Automation\Cron;

use Ordo\Automation\Model\BackgroundJob\BackgroundJobState;
use Ordo\Automation\Model\BackgroundJob\ReorderCycleRecalculationJob;
use Ordo\Automation\Model\Cron\CronRunLogger;

/**
 * The nightly reorder cycle recalculation. Takes the same lock as the admin "Recalculate Now"
 * (ReorderCycleRecalculationJob runs the same CalculateReorderCycle), so two full recalculations
 * never run at once; skipped while one started from the admin is queued or running.
 */
class RecalculateReorderCyclesNightly
{
    public function __construct(
        private readonly CalculateReorderCycle $calculateReorderCycle,
        private readonly BackgroundJobState $jobState,
        private readonly CronRunLogger $cronRunLogger
    ) {
    }

    public function execute(): void
    {
        if (!$this->jobState->claimForScheduledRun(ReorderCycleRecalculationJob::CODE)) {
            $this->cronRunLogger->logSummary(
                'skipped the reorder cycle recalculation: one started from the admin is queued or running'
            );
            return;
        }

        try {
            $this->calculateReorderCycle->execute();
        } finally {
            $this->jobState->release(ReorderCycleRecalculationJob::CODE);
        }
    }
}
