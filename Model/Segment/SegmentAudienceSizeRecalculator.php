<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Segment;

use Magento\Framework\Stdlib\DateTime\DateTime;
use Ordo\Automation\Model\ResourceModel\Segment\CollectionFactory as SegmentCollectionFactory;
use Ordo\Automation\Model\ResourceModel\Segment\SegmentAudienceSizeHistory as SegmentAudienceSizeHistoryResource;

/**
 * Refreshes ordo_segment.estimated_audience_size/audience_size_computed_at - the cached snapshot
 * the segment grid shows (Grid\Collection joins these two columns directly, no per-row resolve).
 * Deliberately a background job rather than resolving on every grid load or admin click:
 * SegmentMemberResolver runs real aggregate queries per condition, which can take minutes on a
 * big store. recalculateAll() is the hourly cron pass; recalculateQueued() is the queue consumer's
 * single-segment recount an admin asked for (Model\Queue\SegmentAudienceSizePublisher).
 *
 * Both claim the segment through AudienceSizeRecountState first, so the same segment is never
 * counted twice at once (cron and consumer, or two consumers), and the cron skips a segment
 * counted within the last AudienceSizeRecountState::COOLDOWN_SECONDS. The result is written with
 * a column-only UPDATE (never a full model save), so it cannot overwrite an admin edit to the
 * segment made while the count was running.
 *
 * Also appends an ordo_segment_audience_size_history row (Model\Segment\SegmentAudienceSizeHistory)
 * - unlike ordo_segment's own columns (overwritten in place), this never updates a previous row,
 * closing the "how has this segment grown/shrunk over the last 3 months" ROADMAP.md gap. A row is
 * written only when the size differs from the segment's previous estimated_audience_size (or it was
 * never computed), so the history is a change log rather than one row per segment per cron run:
 * the size as of any moment is the latest row at or before it.
 */
class SegmentAudienceSizeRecalculator
{
    public function __construct(
        private readonly SegmentCollectionFactory $segmentCollectionFactory,
        private readonly SegmentMemberResolver $segmentMemberResolver,
        private readonly DateTime $dateTime,
        private readonly SegmentAudienceSizeHistoryFactory $segmentAudienceSizeHistoryFactory,
        private readonly SegmentAudienceSizeHistoryResource $segmentAudienceSizeHistoryResource,
        private readonly AudienceSizeRecountState $recountState
    ) {
    }

    /**
     * @return int Number of segments refreshed (segments queued/running elsewhere or counted
     *   within the cooldown are skipped and not counted).
     */
    public function recalculateAll(): int
    {
        $segmentIds = array_map(
            static fn (mixed $segmentId): int => is_numeric($segmentId) ? (int) $segmentId : 0,
            $this->segmentCollectionFactory->create()->getAllIds()
        );
        $now = $this->dateTime->gmtDate();
        $count = 0;

        // One RFM snapshot for the whole pass — without this, every segment with an RFM condition
        // re-runs the whole-base sales_order GROUP BY (the resolver resets its caches per
        // top-level call).
        $this->segmentMemberResolver->beginBatch();

        try {
            foreach ($segmentIds as $segmentId) {
                if (!$this->recountState->claimForCron($segmentId)) {
                    continue;
                }

                $this->recountClaimed($segmentId, $now);
                $count++;
            }
        } finally {
            $this->segmentMemberResolver->endBatch();
        }

        return $count;
    }

    /**
     * Recounts one segment an admin queued (queue consumer). Does nothing if the segment is no
     * longer queued - e.g. a duplicate message, or the segment was deleted.
     *
     * @return int|null The segment's new audience size, or null if it was not claimed.
     */
    public function recalculateQueued(int $segmentId): ?int
    {
        if (!$this->recountState->claimQueued($segmentId)) {
            return null;
        }

        return $this->recountClaimed($segmentId, $this->dateTime->gmtDate());
    }

    private function recountClaimed(int $segmentId, string $now): int
    {
        try {
            $previousSize = $this->recountState->getStatus($segmentId)['size'] ?? null;
            $size = count($this->segmentMemberResolver->getMatchingCustomerIds($segmentId));
            $this->recountState->storeAndRelease($segmentId, $size, $now);
        } catch (\Throwable $e) {
            $this->recountState->release($segmentId);
            throw $e;
        }

        if ($previousSize !== $size) {
            $historyEntry = $this->segmentAudienceSizeHistoryFactory->create();
            $historyEntry->setSegmentId($segmentId);
            $historyEntry->setAudienceSize($size);
            $historyEntry->setComputedAt($now);
            $this->segmentAudienceSizeHistoryResource->save($historyEntry);
        }

        return $size;
    }
}
