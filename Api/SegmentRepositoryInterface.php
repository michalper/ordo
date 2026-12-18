<?php
declare(strict_types=1);

namespace Ordo\Automation\Api;

use Magento\Framework\Api\SearchCriteriaInterface;
use Ordo\Automation\Api\Data\SegmentInterface;
use Ordo\Automation\Api\Data\SegmentSearchResultsInterface;

/**
 * Read-only - segments are built in the admin. See docs/adr/0108.
 */
interface SegmentRepositoryInterface
{
    /**
     * @param int $segmentId
     * @return \Ordo\Automation\Api\Data\SegmentInterface
     * @throws \Magento\Framework\Exception\NoSuchEntityException
     */
    public function getById(int $segmentId): SegmentInterface;

    /**
     * @param \Magento\Framework\Api\SearchCriteriaInterface $searchCriteria
     * @return \Ordo\Automation\Api\Data\SegmentSearchResultsInterface
     */
    public function getList(SearchCriteriaInterface $searchCriteria): SegmentSearchResultsInterface;
}
