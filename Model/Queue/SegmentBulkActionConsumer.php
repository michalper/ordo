<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Queue;

use Magento\Framework\Serialize\SerializerInterface;
use Ordo\Automation\Model\Campaign\Action\BulkActionInterface;
use Ordo\Automation\Model\Campaign\ActionPool;
use Ordo\Automation\Model\Segment\SegmentMemberResolver;
use Psr\Log\LoggerInterface;

/**
 * Consumer side of SegmentBulkActionPublisher — decodes the message and loops the already
 * resolved customer_ids, applying the requested action to each through the same ActionPool
 * registry CampaignDispatcher runs actions from, so the bulk path shares the registered
 * action's own input validation instead of re-implementing add_tag/add_points inline. One
 * customer's failure is logged and skipped, never aborts the rest of the batch.
 *
 * Each customer is claimed (SegmentBulkActionClaimStore, keyed by the message's own batch_id)
 * before the action runs - closes a real redelivery gap: Magento's queue can redeliver a message
 * after a consumer crash (worker killed mid-batch, deploy, OOM), and this loop has no other
 * checkpoint, so a redelivered chunk would otherwise re-apply the action (e.g. add_points, purely
 * additive) to every customer already processed on the crashed attempt, not just the ones never
 * reached.
 *
 * A message without customer_ids is the admin's request for the whole segment
 * (SegmentBulkActionPublisher::publishForSegment()): it is resolved here, off the request
 * thread, and fanned out as chunk messages that keep the same batch_id (docs/adr/0117).
 */
class SegmentBulkActionConsumer
{
    public const ACTION_ADD_TAG = 'add_tag';
    public const ACTION_ADD_POINTS = 'add_points';

    /**
     * How many customers are claimed at once before their actions run - the most a hard worker
     * crash can leave claimed-but-never-applied (see docs/adr/0111).
     */
    public const CLAIM_SUB_BATCH_SIZE = 50;

    public function __construct(
        private readonly ActionPool $actionPool,
        private readonly SerializerInterface $serializer,
        private readonly LoggerInterface $logger,
        private readonly SegmentBulkActionClaimStore $claimStore,
        private readonly SegmentMemberResolver $segmentMemberResolver,
        private readonly SegmentBulkActionPublisher $publisher
    ) {
    }

    public function execute(string $message): void
    {
        try {
            $decoded = $this->serializer->unserialize($message);
        } catch (\Throwable $e) {
            // Same fail-closed shape CampaignDispatchConsumer/VisitorAggregationConsumer already
            // have for an undecodable message - logged and dropped, not requeued or left to
            // crash the consumer uncaught. Every per-customer failure below this point already
            // has its own try/catch; only the decode step itself was missing one.
            $this->logger->error(sprintf(
                'Ordo_Automation: dropped an undecodable segment bulk action message: %s',
                $e->getMessage()
            ));
            return;
        }

        $actionType = (string) ($decoded['action_type'] ?? '');
        /** @var array<string, mixed> $params the request's own key => value map */
        $params = (array) ($decoded['params'] ?? []);
        $customerIds = (array) ($decoded['customer_ids'] ?? []);
        $batchId = (string) ($decoded['batch_id'] ?? '');
        $rawSegmentId = $decoded['segment_id'] ?? null;
        $segmentId = is_numeric($rawSegmentId) ? (int) $rawSegmentId : 0;
        $isSegmentRequest = !isset($decoded['customer_ids']) && $segmentId > 0;

        if ($actionType === '' || ($customerIds === [] && !$isSegmentRequest) || $batchId === '') {
            $this->logger->error(
                'Ordo_Automation: dropped a segment bulk action message with no action_type, '
                . 'customer_ids, or batch_id.'
            );
            return;
        }

        $action = $this->actionPool->get($actionType);
        if (!$action instanceof \Ordo\Automation\Api\Campaign\ActionInterface) {
            $this->logger->error(sprintf(
                'Ordo_Automation: dropped a segment bulk action message with unknown action type "%s".',
                $actionType
            ));
            return;
        }

        if ($isSegmentRequest) {
            $memberIds = $this->segmentMemberResolver->getMatchingCustomerIds($segmentId);
            $this->publisher->publish($segmentId, $actionType, $params, $memberIds, $batchId);
            $this->logger->info(sprintf(
                'Ordo_Automation: queued bulk action "%s" for %d member(s) of segment #%d.',
                $actionType,
                count($memberIds),
                $segmentId
            ));
            return;
        }

        $customerIds = array_map(static fn (mixed $customerId): int => (int) $customerId, $customerIds);

        $applied = 0;

        // Claimed in small sub-batches right before each one runs, not the whole chunk up front:
        // a hard crash (OOM, kill -9, deploy) leaves every claimed row in place with no chance to
        // unclaim, so claiming all of a 500-customer chunk first meant a redelivery found everyone
        // claimed and silently skipped every customer the crashed attempt never reached. Now at
        // most one sub-batch can be lost that way, while still costing one SELECT + one bulk
        // INSERT per sub-batch instead of one query per customer. See docs/adr/0111.
        foreach (array_chunk($customerIds, self::CLAIM_SUB_BATCH_SIZE) as $subBatch) {
            $claimed = $this->claimStore->claimBatch($batchId, $subBatch);
            if ($action instanceof BulkActionInterface) {
                $applied += $this->applyInBulk($action, $actionType, $params, $batchId, $claimed);
                continue;
            }

            $claimedCustomerIds = array_flip($claimed);

            foreach ($subBatch as $customerId) {
                if (!isset($claimedCustomerIds[$customerId])) {
                    // Already applied on an earlier (now-redelivered) attempt at this exact message -
                    // must not run the action again.
                    continue;
                }

                try {
                    $context = ['customer_id' => $customerId];
                    $action->execute($context, $params);
                    $applied++;
                } catch (\Throwable $e) {
                    // Roll back the claim just made above - otherwise a redelivery of this exact
                    // message (the real scenario this claim store exists for) would see this
                    // customer as already claimed and skip them forever, even though the action
                    // never actually ran for them.
                    $this->claimStore->unclaim($batchId, $customerId);
                    $this->logger->error(sprintf(
                        'Ordo_Automation: failed to apply bulk action "%s" to customer #%d: %s',
                        $actionType,
                        $customerId,
                        $e->getMessage()
                    ));
                }
            }
        }

        $this->logger->info(sprintf(
            'Ordo_Automation: applied bulk action "%s" to %d/%d segment members.',
            $actionType,
            $applied,
            count($customerIds)
        ));
    }

    /**
     * @param array<string, mixed> $params
     * @param int[] $customerIds customers this attempt just claimed
     * @return int how many customers the action was applied to
     */
    private function applyInBulk(
        BulkActionInterface $action,
        string $actionType,
        array $params,
        string $batchId,
        array $customerIds
    ): int {
        if ($customerIds === []) {
            return 0;
        }

        try {
            $action->executeForCustomers($customerIds, $params);

            return count($customerIds);
        } catch (\Throwable $e) {
            foreach ($customerIds as $customerId) {
                $this->claimStore->unclaim($batchId, $customerId);
            }
            $this->logger->error(sprintf(
                'Ordo_Automation: failed to apply bulk action "%s" to %d customers: %s',
                $actionType,
                count($customerIds),
                $e->getMessage()
            ));

            return 0;
        }
    }
}
