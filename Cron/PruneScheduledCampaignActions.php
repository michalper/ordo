<?php
declare(strict_types=1);

namespace Ordo\Automation\Cron;

use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\Cron\BatchedRowDeleter;
use Ordo\Automation\Model\Cron\CronRunLogger;

/**
 * Deletes ordo_campaign_scheduled_action rows that already ran (executed_at set) more than the
 * configured number of days ago (default 90). Every delayed step of every campaign leaves one row
 * behind once it runs, and nothing reads a run row again: the resume cron and the "already in
 * this campaign" check both look only at rows with executed_at IS NULL, which this never deletes
 * (a NULL never matches executed_at < ?). The index ORDO_CAMPAIGN_SCHEDULED_ACTION_EXECUTED_AT_RUN_AT
 * covers the range.
 */
class PruneScheduledCampaignActions extends AbstractSingleColumnRetentionPruneCron
{
    public function __construct(
        private readonly Config $config,
        BatchedRowDeleter $batchedRowDeleter,
        CronRunLogger $cronRunLogger
    ) {
        parent::__construct($batchedRowDeleter, $cronRunLogger);
    }

    protected function tableName(): string
    {
        return 'ordo_campaign_scheduled_action';
    }

    protected function timestampColumn(): string
    {
        return 'executed_at';
    }

    protected function retentionDays(): int
    {
        return $this->config->getScheduledActionRetentionDays();
    }

    protected function rowNounPhrase(): string
    {
        return 'finished delayed campaign steps';
    }
}
