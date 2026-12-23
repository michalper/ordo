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
 *
 * The same pass also rewrites the segment's stored membership (Model\Segment\SegmentMemberStore,
 * docs/adr/0117) from the ids it just resolved, so the readers of that table are exactly as fresh
 * as the audience size the grid shows.
 */
class SegmentAudienceSizeRecalculator
{
    /**
     * Counts of one segment in a row when it is edited during each of them.
     */
    private const int MAX_ATTEMPTS = 3;

    public function __construct(
        private readonly SegmentCollectionFactory $segmentCollectionFactory,
        private readonly SegmentMemberResolver $segmentMemberResolver,
        private readonly DateTime $dateTime,
        private readonly SegmentAudienceSizeHistoryFactory $segmentAudienceSizeHistoryFactory,
        private readonly SegmentAudienceSizeHistoryResource $segmentAudienceSizeHistoryResource,
        private readonly AudienceSizeRecountState $recountState,
        private readonly SegmentMemberStore $memberStore,
        private readonly MembershipChangePublisher $changePublisher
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

                if ($this->recountClaimed($segmentId, $now) !== null) {
                    $count++;
                }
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
     * @return int|null The segment's new audience size, or null if it was not claimed or was being
     *   edited all the time (the next cron pass counts it).
     */
    public function recalculateQueued(int $segmentId): ?int
    {
        if (!$this->recountState->claimQueued($segmentId)) {
            return null;
        }

        return $this->recountClaimed($segmentId, $this->dateTime->gmtDate());
    }

    /**
     * Recounts the segment (and so rewrites its stored membership) unless that membership is
     * younger than $maxAgeSeconds - for a background caller that needs the membership no older
     * than that (segment_blast). Goes through the same lock as the cron.
     *
     * @return bool true if the stored membership is now fresh enough to read; false if it is
     *   stale but another recount of this segment is queued/running, or the segment is gone.
     */
    public function refreshMembershipIfOlderThan(int $segmentId, int $maxAgeSeconds): bool
    {
        $computedAt = $this->memberStore->getComputedAt($segmentId);
        $freshAfter = $this->dateTime->gmtDate(null, $this->dateTime->gmtTimestamp() - $maxAgeSeconds);
        if ($computedAt !== null && $computedAt >= $freshAfter) {
            return true;
        }

        if (!$this->recountState->claimForCron($segmentId)) {
            return false;
        }

        return $this->recountClaimed($segmentId, $this->dateTime->gmtDate()) !== null;
    }

    /**
     * An edit made during the count makes its result an answer to the old conditions: it is thrown
     * away and the segment is counted again. Stored, it would look like the list for the new
     * conditions, and the next count would announce the difference between the two as customers who
     * joined and left.
     */
    private function recountClaimed(int $segmentId, string $now): ?int
    {
        try {
            $previousSize = $this->recountState->getStatus($segmentId)['size'] ?? null;
            $attempt = 0;
            do {
                if (++$attempt > self::MAX_ATTEMPTS) {
                    $this->recountState->release($segmentId);

                    return null;
                }

                $definition = $this->recountState->getDefinition($segmentId);
                $hadList = $this->memberStore->getComputedAt($segmentId) !== null;
                $customerIds = $this->segmentMemberResolver->getMatchingCustomerIds($segmentId);
                $size = count($customerIds);
                $changes = $this->memberStore->replace($segmentId, $customerIds);
            } while (!$this->recountState->storeAndRelease($segmentId, $definition, $size, $now));
        } catch (\Throwable $e) {
            $this->recountState->release($segmentId);
            throw $e;
        }

        // Without a previous list for the same conditions everybody would count as new.
        if ($hadList) {
            $this->changePublisher->publish($segmentId, $changes);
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
