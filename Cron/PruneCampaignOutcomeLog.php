<?php
declare(strict_types=1);

namespace Ordo\Automation\Cron;

/**
 * Prunes ordo_campaign_outcome_log into ordo_campaign_outcome_rollup, so campaign totals and
 * split-test results don't change. Converted rows are kept: the revenue report, the customer card
 * and attribution read them per order and per customer.
 */
class PruneCampaignOutcomeLog extends AbstractPruneOutcomeLog
{
    protected function logTable(): string
    {
        return 'ordo_campaign_outcome_log';
    }

    protected function rollupTable(): string
    {
        return 'ordo_campaign_outcome_rollup';
    }

    protected function rowLabel(): string
    {
        return 'campaign sends';
    }

    protected function keyColumns(): array
    {
        return ['campaign_id', 'variant', 'is_holdout'];
    }

    protected function toRollupKey(array $row): array
    {
        return [
            'campaign_id' => (int) $row['campaign_id'],
            'variant' => (string) ($row['variant'] ?? ''),
            'is_holdout' => (int) $row['is_holdout'],
        ];
    }
}
