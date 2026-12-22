<?php
declare(strict_types=1);

namespace Ordo\Automation\Cron;

/**
 * Prunes ordo_trigger_outcome_log into ordo_trigger_outcome_rollup, so the sent counts and response
 * rates on the dashboard don't change. Rows with an order are kept: the dashboard sums the revenue
 * of those orders.
 */
class PruneTriggerOutcomeLog extends AbstractPruneOutcomeLog
{
    protected function logTable(): string
    {
        return 'ordo_trigger_outcome_log';
    }

    protected function rollupTable(): string
    {
        return 'ordo_trigger_outcome_rollup';
    }

    protected function rowLabel(): string
    {
        return 'reminder sends';
    }

    protected function keyColumns(): array
    {
        return ['trigger_type'];
    }

    protected function toRollupKey(array $row): array
    {
        return ['trigger_type' => (string) $row['trigger_type']];
    }
}
