<?php
declare(strict_types=1);

namespace Ordo\Automation\Api;

/**
 * Who is in a segment, and which segments a customer is in - computed live from the segment's
 * conditions, the same way a campaign's in_segment condition sees it. A disabled segment has no
 * members. See docs/adr/0108.
 */
interface SegmentMembershipInterface
{
    /**
     * @param int $segmentId
     * @return int[]
     * @throws \Magento\Framework\Exception\NoSuchEntityException
     */
    public function getCustomerIds(int $segmentId): array;

    /**
     * @param int $customerId
     * @return int[]
     */
    public function getSegmentIds(int $customerId): array;
}
