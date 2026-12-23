<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Segment;

use Ordo\Automation\Api\Data\CampaignTriggerInterface;
use Ordo\Automation\Model\CampaignDispatcher;
use Ordo\Automation\Model\Queue\CampaignDispatchPublisher;
use Psr\Log\LoggerInterface;

/**
 * Tells campaigns who joined or left a segment between two counts of it (docs/adr/0156).
 */
class MembershipChangePublisher
{
    public function __construct(
        private readonly CampaignDispatcher $campaignDispatcher,
        private readonly CampaignDispatchPublisher $publisher,
        private readonly SegmentMatcher $segmentMatcher,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Never throws: the count is already stored, and the other segments of the same cron run wait.
     *
     * @param array{joined: int[], left: int[]} $changes
     */
    public function publish(int $segmentId, array $changes): void
    {
        try {
            $this->publishEvent(CampaignTriggerInterface::TRIGGER_SEGMENT_JOINED, $segmentId, $changes['joined']);
            $this->publishEvent(CampaignTriggerInterface::TRIGGER_SEGMENT_LEFT, $segmentId, $changes['left']);
        } catch (\Throwable $e) {
            $this->logger->error(sprintf(
                'Ordo_Automation: campaigns were not told about changes in segment #%d: %s',
                $segmentId,
                $e->getMessage()
            ));
        }
    }

    /**
     * @param int[] $customerIds
     */
    private function publishEvent(string $triggerEvent, int $segmentId, array $customerIds): void
    {
        if ($customerIds === []
            || !$this->campaignDispatcher->hasCampaignsForTrigger($triggerEvent, ['segment_id' => $segmentId])
            || !$this->segmentMatcher->isSegmentEnabled($segmentId)
        ) {
            return;
        }

        $this->publisher->publishMany($triggerEvent, array_values(array_map(
            static fn (int $customerId): array => ['customer_id' => $customerId, 'segment_id' => $segmentId],
            $customerIds
        )));
    }
}
