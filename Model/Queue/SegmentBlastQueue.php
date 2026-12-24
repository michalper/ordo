<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Queue;

use Magento\Framework\Lock\LockManagerInterface;
use Magento\Framework\MessageQueue\PublisherInterface;
use Magento\Framework\Serialize\SerializerInterface;
use Ordo\Automation\Api\Data\CampaignTriggerInterface;
use Ordo\Automation\Cron\DispatchSegmentBlastCampaigns;

/**
 * Sends segment blasts in the bulk queue consumer instead of the cron process (ADR 0172). The
 * message says only "go on with the blasts": who still has to get one is read from the segment and
 * the claim table on every run, so a lost or doubled message neither loses nor repeats a send.
 *
 * A run is one slice (see AbstractTriggerRowClaimedDispatchCron's limits) and asks for the next one
 * itself, so other bulk work gets its turn in between and no message is held for hours.
 */
class SegmentBlastQueue
{
    private const string LOCK = 'ordo_segment_blast';

    public function __construct(
        private readonly PublisherInterface $publisher,
        private readonly SerializerInterface $serializer,
        private readonly LockManagerInterface $lockManager,
        private readonly DispatchSegmentBlastCampaigns $segmentBlast
    ) {
    }

    /**
     * Cron entry point: starts the sending when somebody waits for a blast and no run is on.
     */
    public function requestRun(): void
    {
        if (!$this->lockManager->isLocked(self::LOCK) && $this->segmentBlast->hasCustomersLeft()) {
            $this->publish();
        }
    }

    /**
     * Consumer entry point.
     */
    public function run(): void
    {
        if (!$this->lockManager->lock(self::LOCK, 0)) {
            // A run is on and asks for the next one itself.
            return;
        }

        try {
            $this->segmentBlast->execute();
        } finally {
            $this->lockManager->unlock(self::LOCK);
        }

        if ($this->segmentBlast->shouldContinueNow()) {
            $this->publish();
        }
    }

    private function publish(): void
    {
        $this->publisher->publish(
            CampaignDispatchPublisher::BULK_TOPIC,
            $this->serializer->serialize(['trigger_event' => CampaignTriggerInterface::TRIGGER_SEGMENT_BLAST])
        );
    }
}
