<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Segment;

use Magento\Framework\Stdlib\DateTime\DateTime;
use Ordo\Automation\Model\ResourceModel\Segment as SegmentResource;
use Ordo\Automation\Model\ResourceModel\Segment\CollectionFactory as SegmentCollectionFactory;
use Ordo\Automation\Model\ResourceModel\Segment\SegmentAudienceSizeHistory as SegmentAudienceSizeHistoryResource;

/**
 * Refreshes ordo_segment.estimated_audience_size/audience_size_computed_at for every segment -
 * the cached snapshot the segment grid shows (Grid\Collection joins these two columns directly,
 * no per-row resolve). Deliberately a periodic batch job rather than resolving on every grid
 * load: SegmentMemberResolver runs real aggregate queries per condition, and a grid can list many
 * segments at once, so paying that cost once per segment per cron run scales far better than once
 * per segment per admin page view. The segment edit page's own "Estimated audience size" counter
 * is the live, on-demand equivalent for a single segment (Controller\Adminhtml\Segment\
 * AudienceSize), used there instead of this cache because only one segment is in view.
 *
 * Also appends an ordo_segment_audience_size_history row (Model\Segment\SegmentAudienceSizeHistory)
 * - unlike ordo_segment's own columns (overwritten in place), this never updates a previous row,
 * closing the "how has this segment grown/shrunk over the last 3 months" ROADMAP.md gap. A row is
 * written only when the size differs from the segment's previous estimated_audience_size (or it was
 * never computed), so the history is a change log rather than one row per segment per cron run:
 * the size as of any moment is the latest row at or before it. The previous cached value is the
 * comparison point because it is always written together with the latest history row, so it costs
 * no extra query per segment.
 */
class SegmentAudienceSizeRecalculator
{
    public function __construct(
        private readonly SegmentCollectionFactory $segmentCollectionFactory,
        private readonly SegmentResource $segmentResource,
        private readonly SegmentMemberResolver $segmentMemberResolver,
        private readonly DateTime $dateTime,
        private readonly SegmentAudienceSizeHistoryFactory $segmentAudienceSizeHistoryFactory,
        private readonly SegmentAudienceSizeHistoryResource $segmentAudienceSizeHistoryResource
    ) {
    }

    /**
     * @return int Number of segments refreshed.
     */
    public function recalculateAll(): int
    {
        $collection = $this->segmentCollectionFactory->create();
        $now = $this->dateTime->gmtDate();
        $count = 0;

        // One RFM snapshot for the whole pass — without this, every segment with an RFM condition
        // re-runs the whole-base sales_order GROUP BY (the resolver resets its caches per
        // top-level call).
        $this->segmentMemberResolver->beginBatch();

        try {
            /** @var \Ordo\Automation\Model\Segment $segment */
            foreach ($collection as $segment) {
                $segmentId = (int) $segment->getEntityId();
                $size = count($this->segmentMemberResolver->getMatchingCustomerIds($segmentId));
                $previousSize = $segment->getData('estimated_audience_size');

                $segment->setData('estimated_audience_size', $size);
                $segment->setData('audience_size_computed_at', $now);
                $this->segmentResource->save($segment);

                if (!is_numeric($previousSize) || (int) $previousSize !== $size) {
                    $historyEntry = $this->segmentAudienceSizeHistoryFactory->create();
                    $historyEntry->setSegmentId($segmentId);
                    $historyEntry->setAudienceSize($size);
                    $historyEntry->setComputedAt($now);
                    $this->segmentAudienceSizeHistoryResource->save($historyEntry);
                }

                $count++;
            }
        } finally {
            $this->segmentMemberResolver->endBatch();
        }

        return $count;
    }
}
