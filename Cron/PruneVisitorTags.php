<?php
declare(strict_types=1);

namespace Ordo\Automation\Cron;

use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\Cron\BatchedRowDeleter;
use Ordo\Automation\Model\Cron\CronRunLogger;

/**
 * Deletes anonymous visitors' tags (ordo_visitor_tag) added more than the configured number of
 * days ago (default 90). One row per tag per visitor cookie, and most cookies never come back, so
 * the table otherwise grows with every visitor the store ever had. Customer tags
 * (ordo_customer_tag) are not touched. A pruned tag is added again, and its "tag added" trigger
 * fires again, if the visitor repeats the behaviour - after 90 days that is new interest.
 */
class PruneVisitorTags extends AbstractSingleColumnRetentionPruneCron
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
        return 'ordo_visitor_tag';
    }

    protected function timestampColumn(): string
    {
        return 'added_at';
    }

    protected function retentionDays(): int
    {
        return $this->config->getVisitorTagRetentionDays();
    }

    protected function rowNounPhrase(): string
    {
        return 'anonymous visitor tags';
    }
}
