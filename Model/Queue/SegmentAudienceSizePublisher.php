<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Queue;

use Magento\Framework\MessageQueue\PublisherInterface;
use Ordo\Automation\Model\Segment\AudienceSizeRecountState;

/**
 * Queues an admin's "recount this segment's audience size" request (the edit page's Refresh
 * button, the grid's mass action) instead of counting inside the HTTP request - a count can take
 * minutes on a big store. Only the request that flips the segment idle -> queued
 * (AudienceSizeRecountState::requestRecount()) publishes, so repeated clicks, a second admin, or
 * a segment counted within the cooldown never add another message. The message is just the
 * segment id; SegmentAudienceSizeConsumer does the counting.
 */
class SegmentAudienceSizePublisher
{
    public const TOPIC = 'ordo.automation.segment.audience_size';

    public function __construct(
        private readonly PublisherInterface $publisher,
        private readonly AudienceSizeRecountState $recountState
    ) {
    }

    /**
     * @return bool true if a recount was queued, false if skipped (already queued/running,
     *   counted within the cooldown, or no such segment).
     */
    public function request(int $segmentId): bool
    {
        if (!$this->recountState->requestRecount($segmentId)) {
            return false;
        }

        try {
            $this->publisher->publish(self::TOPIC, (string) $segmentId);
        } catch (\Throwable $e) {
            // Nothing will ever consume a message that was never published - don't leave the
            // segment locked as queued until the stale timeout.
            $this->recountState->release($segmentId);
            throw $e;
        }

        return true;
    }
}
