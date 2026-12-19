<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Segment;

use Magento\Framework\Exception\LocalizedException;
use Ordo\Automation\Api\SegmentMembershipInterface;
use Ordo\Automation\Api\SegmentRepositoryInterface;
use Ordo\Automation\Model\Queue\SegmentAudienceSizePublisher;
use Ordo\Automation\Model\ResourceModel\Segment\CollectionFactory as SegmentCollectionFactory;
use Ordo\Automation\Model\Segment;

class SegmentMembership implements SegmentMembershipInterface
{
    public function __construct(
        private readonly SegmentRepositoryInterface $segmentRepository,
        private readonly SegmentMemberStore $memberStore,
        private readonly SegmentAudienceSizePublisher $audienceSizePublisher,
        private readonly SegmentCollectionFactory $segmentCollectionFactory,
        private readonly SegmentMatcher $segmentMatcher
    ) {
    }

    public function getCustomerIds(
        int $segmentId,
        int $pageSize = 1000,
        int $currentPage = 1
    ): array {
        if (!$this->segmentRepository->getById($segmentId)->isEnabled()) {
            return [];
        }

        if ($this->memberStore->getComputedAt($segmentId) === null) {
            $this->audienceSizePublisher->request($segmentId);

            throw new LocalizedException(__(
                'The members of segment %1 have not been calculated yet. The calculation has been'
                . ' started - please try again in a few minutes.',
                $segmentId
            ));
        }

        return $this->memberStore->fetchCustomerIdsPage(
            $segmentId,
            max(1, min(self::MAX_PAGE_SIZE, $pageSize)),
            max(1, $currentPage)
        );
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
