<?php
declare(strict_types=1);

namespace Ordo\Automation\Api;

/**
 * Who is in a segment, and which segments a customer is in. A disabled segment has no members.
 * See docs/adr/0108.
 *
 * getCustomerIds() reads the stored membership written by the segment's audience-size recount
 * (hourly, or when an admin clicks Recalculate), one page at a time, ascending by customer id - it
 * is as fresh as that recount, not live (docs/adr/0117). getSegmentIds() evaluates the customer
 * against each enabled segment live, the same way a campaign's in_segment condition sees it.
 */
interface SegmentMembershipInterface
{
    public const int MAX_PAGE_SIZE = 5000;

    /**
     * @param int $segmentId
     * @param int $pageSize customer ids per page, 1 to 5000 (default 1000)
     * @param int $currentPage 1-based page number; a page past the end is empty
     * @return int[]
     * @throws \Magento\Framework\Exception\NoSuchEntityException
     * @throws \Magento\Framework\Exception\LocalizedException when the segment's members have not
     *   been calculated yet for its current definition (a calculation is queued - retry shortly)
     */
    public function getCustomerIds(
        int $segmentId,
        int $pageSize = 1000,
        int $currentPage = 1
    ): array;

    /**
     * @param int $customerId
     * @return int[]
     */
    public function getSegmentIds(int $customerId): array;
}
