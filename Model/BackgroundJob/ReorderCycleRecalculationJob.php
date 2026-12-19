<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\BackgroundJob;

use Ordo\Automation\Cron\CalculateReorderCycle;

/**
 * The Reorder Cycles grid's "Recalculate Now": the same full recalculation the nightly cron runs,
 * queued instead of run inside the admin's request.
 */
class ReorderCycleRecalculationJob implements BackgroundJobInterface
{
    public const string CODE = 'reorder_cycle_recalculation';

    public function __construct(
        private readonly CalculateReorderCycle $calculateReorderCycle
    ) {
    }

    public function run(): string
    {
        return sprintf('Recalculated %d reorder cycle(s).', $this->calculateReorderCycle->execute());
    }
}
