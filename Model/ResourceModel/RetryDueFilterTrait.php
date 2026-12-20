<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\ResourceModel;

/**
 * Shared addDueFilter() for the three retry-row collections (CampaignActionRetry,
 * MessageSendRetry, PushSendRetry) - the selection half of the claim contract
 * ClaimsRetryRowTrait implements, so the two can't drift on what "due" means.
 */
trait RetryDueFilterTrait
{
    /**
     * Every row due to be retried right now and not yet exhausted - the Cron\RetryFailed* crons'
     * own selection criteria. A row whose attempts has already reached the configured max is
     * excluded here rather than deleted, so it stays visible as a dead letter without ever being
     * picked up again.
     *
     * One page at a time, after $afterId in primary-key order (keyset paging): a row a run skips
     * stays due, so re-reading "the first page" could return it forever - paging by id always
     * moves on. Id order is enqueue order, so the oldest failures still go first.
     */
    public function addDueFilter(string $now, int $maxAttempts, int $afterId, int $pageSize): self
    {
        $this->addFieldToFilter('next_retry_at', ['lteq' => $now]);
        $this->addFieldToFilter('attempts', ['lt' => $maxAttempts]);
        $this->addFieldToFilter('entity_id', ['gt' => $afterId]);
        $this->setOrder('entity_id', self::SORT_ORDER_ASC);
        $this->setPageSize($pageSize);
        $this->setCurPage(1);
        return $this;
    }
}
