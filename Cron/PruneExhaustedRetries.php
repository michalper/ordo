<?php
declare(strict_types=1);

namespace Ordo\Automation\Cron;

use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\Cron\BatchedRowDeleter;
use Ordo\Automation\Model\Cron\CronRunLogger;

/**
 * Deletes retry rows that ran out of attempts (the retry crons leave them in place as dead letters
 * for investigation) once their last scheduled retry is more than the configured number of days
 * old (default 90). Rows still being retried (attempts below the cron's own max) are never touched.
 * next_retry_at is the last time the row was claimed or rescheduled, so "next_retry_at < cutoff"
 * means nothing happened to it since; the (next_retry_at, attempts) index covers the range.
 */
class PruneExhaustedRetries
{
    /** Table => the max attempts of the cron that retries it. */
    private const array TABLES = [
        'ordo_campaign_action_retry' => RetryFailedCampaignActions::MAX_ATTEMPTS,
        'ordo_message_send_retry' => RetryFailedMessageSends::MAX_ATTEMPTS,
        'ordo_push_send_retry' => RetryFailedPushSends::MAX_ATTEMPTS,
    ];

    public function __construct(
        private readonly Config $config,
        private readonly BatchedRowDeleter $batchedRowDeleter,
        private readonly CronRunLogger $cronRunLogger
    ) {
    }

    public function execute(): void
    {
        $days = $this->config->getExhaustedRetryRetentionDays();
        $cutoff = date('Y-m-d H:i:s', (int) strtotime("-{$days} days"));
        $deadline = $this->batchedRowDeleter->deadline();
        $deleted = [];

        foreach (self::TABLES as $table => $maxAttempts) {
            $count = $this->batchedRowDeleter->deleteWhere(
                $table,
                ['next_retry_at < ?' => $cutoff, 'attempts >= ?' => $maxAttempts],
                $deadline
            );
            $deleted[] = $table . ' ' . $count;
        }

        $this->cronRunLogger->logSummary(sprintf(
            'pruned failed sends that ran out of retries more than %d days ago (%s)',
            $days,
            implode(', ', $deleted)
        ));
    }
}
