<?php
declare(strict_types=1);

namespace Ordo\Automation\Api;

use Magento\Framework\Api\SearchCriteriaInterface;
use Ordo\Automation\Api\Data\MessageLogSearchResultsInterface;

/**
 * Read-only - rows are written by the senders themselves. Filter by customer_id, campaign_id,
 * channel, status or sent_at through searchCriteria. See docs/adr/0108.
 */
interface MessageLogRepositoryInterface
{
    /**
     * @param \Magento\Framework\Api\SearchCriteriaInterface $searchCriteria
     * @return \Ordo\Automation\Api\Data\MessageLogSearchResultsInterface
     */
    public function getList(SearchCriteriaInterface $searchCriteria): MessageLogSearchResultsInterface;
}
