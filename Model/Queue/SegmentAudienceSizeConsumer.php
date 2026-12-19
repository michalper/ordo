<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Queue;

use Ordo\Automation\Model\Segment\SegmentAudienceSizeRecalculator;
use Psr\Log\LoggerInterface;

/**
 * Consumer side of SegmentAudienceSizePublisher: recounts one segment's audience size and stores
 * it (SegmentAudienceSizeRecalculator::recalculateQueued(), which claims the segment first, so a
 * duplicate or redelivered message never counts it twice at once). Runs as a single, sequential
 * consumer process (see etc/queue_consumer.xml), so admin requests are worked off one segment at
 * a time instead of hitting the database in parallel.
 */
class SegmentAudienceSizeConsumer
{
    public function __construct(
        private readonly SegmentAudienceSizeRecalculator $segmentAudienceSizeRecalculator,
        private readonly LoggerInterface $logger
    ) {
    }

    public function execute(string $message): void
    {
        $segmentId = (int) $message;
        if ($segmentId <= 0) {
            $this->logger->error(sprintf(
                'Ordo_Automation: dropped an audience size recount message with no valid segment id: "%s"',
                $message
            ));
            return;
        }

        try {
            $this->segmentAudienceSizeRecalculator->recalculateQueued($segmentId);
        } catch (\Throwable $e) {
            // The recalculator already released the segment, so the admin can simply ask again.
            $this->logger->error(sprintf(
                'Ordo_Automation: audience size recount for segment #%d failed: %s',
                $segmentId,
                $e->getMessage()
            ));
        }
    }
}
