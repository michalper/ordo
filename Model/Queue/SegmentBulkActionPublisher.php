<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Queue;

use Magento\Framework\DataObject\IdentityGeneratorInterface;
use Magento\Framework\MessageQueue\PublisherInterface;
use Magento\Framework\Serialize\SerializerInterface;

/**
 * Publishes a bulk action ("add_tag"/"add_points") for a segment, in two steps:
 *
 * 1. publishForSegment() (the admin request): one message with the segment id, action and params
 *    and no customer ids - the request never resolves the segment (docs/adr/0117).
 * 2. SegmentBulkActionConsumer resolves the segment when it picks that message up and calls
 *    publish() with the resolved ids, which fans them out as CHUNK_SIZE-sized messages.
 *
 * Chunked rather than one giant list: a segment matching thousands of customers would otherwise
 * mean one very long, uncheckpointed loop - if the worker dies partway (deploy, OOM, restart),
 * losing one chunk loses at most CHUNK_SIZE customers' worth of progress, not the whole batch.
 *
 * Every message of one bulk action carries the same batch_id, generated once when the admin
 * queues it (not derived from segment_id/action_type, which can legitimately repeat across
 * unrelated bulk actions). SegmentBulkActionConsumer claims (batch_id, customer_id) pairs via
 * SegmentBulkActionClaimStore before acting, so neither a redelivered chunk nor a redelivered
 * segment message (which fans out again) can re-apply the action to a customer already processed.
 */
class SegmentBulkActionPublisher
{
    public const TOPIC = 'ordo.automation.segment.bulk_action';
    public const CHUNK_SIZE = 500;

    public function __construct(
        private readonly PublisherInterface $publisher,
        private readonly SerializerInterface $serializer,
        private readonly IdentityGeneratorInterface $identityGenerator
    ) {
    }

    /**
     * Queues the action for everyone in the segment; the consumer resolves who that is.
     *
     * @param array<string, mixed> $params
     */
    public function publishForSegment(int $segmentId, string $actionType, array $params): void
    {
        $this->publisher->publish(self::TOPIC, $this->serializer->serialize([
            'segment_id' => $segmentId,
            'action_type' => $actionType,
            'params' => $params,
            'batch_id' => $this->identityGenerator->generateId(),
        ]));
    }

    /**
     * @param array<mixed> $params passed through to every chunk as received
     * @param int[] $customerIds
     * @param string $batchId the bulk action's batch_id; all of its chunks share it
     */
    public function publish(
        int $segmentId,
        string $actionType,
        array $params,
        array $customerIds,
        string $batchId
    ): void {
        foreach (array_chunk(array_values($customerIds), self::CHUNK_SIZE) as $chunk) {
            $payload = $this->serializer->serialize([
                'segment_id' => $segmentId,
                'action_type' => $actionType,
                'params' => $params,
                'customer_ids' => $chunk,
                'batch_id' => $batchId,
            ]);

            $this->publisher->publish(self::TOPIC, $payload);
        }
    }
}
