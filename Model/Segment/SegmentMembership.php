<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Segment;

use Ordo\Automation\Api\SegmentMembershipInterface;
use Ordo\Automation\Api\SegmentRepositoryInterface;
use Ordo\Automation\Model\ResourceModel\Segment\CollectionFactory as SegmentCollectionFactory;
use Ordo\Automation\Model\Segment;

class SegmentMembership implements SegmentMembershipInterface
{
    public function __construct(
        private readonly SegmentRepositoryInterface $segmentRepository,
        private readonly SegmentMemberResolver $segmentMemberResolver,
        private readonly SegmentCollectionFactory $segmentCollectionFactory,
        private readonly SegmentMatcher $segmentMatcher
    ) {
    }

    public function getCustomerIds(int $segmentId): array
    {
        if (!$this->segmentRepository->getById($segmentId)->isEnabled()) {
            return [];
        }

        return array_values(array_map(
            static fn ($customerId): int => (int) $customerId,
            $this->segmentMemberResolver->getMatchingCustomerIds($segmentId)
        ));
    }

    public function getSegmentIds(int $customerId): array
    {
        $segments = $this->segmentCollectionFactory->create();
        $segments->addFieldToFilter('enabled', '1');

        $segmentIds = [];
        foreach ($segments as $segment) {
            if (!$segment instanceof Segment) {
                continue;
            }

            $segmentId = (int) $segment->getEntityId();
            if ($this->segmentMatcher->isCustomerInSegment($segmentId, $customerId)) {
                $segmentIds[] = $segmentId;
            }
        }

        return $segmentIds;
    }
}
