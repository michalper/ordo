<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Queue;

use Magento\Framework\Serialize\SerializerInterface;
use Ordo\Automation\Api\Data\CampaignTriggerInterface;
use Ordo\Automation\Model\CampaignDispatchDeadLetterFactory;
use Ordo\Automation\Model\CampaignDispatcher;
use Ordo\Automation\Model\ResourceModel\CampaignDispatchDeadLetter as CampaignDispatchDeadLetterResource;
use Psr\Log\LoggerInterface;

/**
 * Consumer side of CampaignDispatchPublisher — decodes the message and runs the same
 * CampaignDispatcher::dispatch() the old synchronous observers called directly, just off the
 * request thread. A malformed message is logged and dropped, not requeued: there's no sender
 * left to retry against, only a queue worker.
 *
 * Anything this can't recover from (an undecodable message, or an exception dispatch() itself
 * didn't already swallow internally - see CampaignDispatcher's own per-campaign try/catch) is now
 * caught here and persisted to ordo_campaign_dispatch_dead_letter instead of propagating
 * uncaught. Previously such a message was simply lost with only a framework-level error log; this
 * doesn't retry it (there's no automatic re-processing of dead letters), it just makes the
 * failure visible instead of silent.
 */
class CampaignDispatchConsumer
{
    public function __construct(
        private readonly CampaignDispatcher $campaignDispatcher,
        private readonly SerializerInterface $serializer,
        private readonly LoggerInterface $logger,
        private readonly CampaignDispatchGuard $dispatchGuard,
        private readonly CampaignDispatchDeadLetterFactory $deadLetterFactory,
        private readonly CampaignDispatchDeadLetterResource $deadLetterResource,
        private readonly CampaignDispatchPublisher $campaignDispatchPublisher,
        private readonly LoadedCustomerReleaser $loadedCustomerReleaser,
        private readonly SegmentBlastQueue $segmentBlastQueue
    ) {
    }

    public function execute(string $message): void
    {
        $this->consume($message, false);
    }

    /**
     * Handler of the bulk queue (CampaignDispatchPublisher::BULK_TOPIC): same work, but triggers
     * caused by these messages are published back to the bulk queue.
     */
    public function executeBulk(string $message): void
    {
        $this->consume($message, true);
    }

    private function consume(string $message, bool $fromBulk): void
    {
        try {
            $decoded = $this->serializer->unserialize($message);
        } catch (\Throwable $e) {
            $this->deadLetter($message, null, $e);
            return;
        }

        $triggerEvent = (string) ($decoded['trigger_event'] ?? '');

        if ($triggerEvent === '') {
            $this->logger->error('Ordo_Automation: dropped a campaign dispatch message with no trigger_event.');
            return;
        }

        if ($triggerEvent === CampaignTriggerInterface::TRIGGER_SEGMENT_BLAST) {
            $this->continueSegmentBlasts();
            return;
        }

        // CampaignDispatchPublisher::publishMany(): many contexts for the same trigger in one
        // message, each dispatched exactly as if it had been its own message.
        if (is_array($decoded['contexts'] ?? null)) {
            foreach ($decoded['contexts'] as $rawContext) {
                $context = $this->contextOf($rawContext);
                $singleMessage = (string) $this->serializer->serialize([
                    'trigger_event' => $triggerEvent,
                    'context' => $context,
                ]);
                $this->dispatchOne($triggerEvent, $context, $singleMessage, $fromBulk);
            }

            return;
        }

        $this->dispatchOne($triggerEvent, $this->contextOf($decoded['context'] ?? []), $message, $fromBulk);
    }

    /**
     * No dead letter: the next cron scan starts the blasts again by itself.
     */
    private function continueSegmentBlasts(): void
    {
        try {
            $this->segmentBlastQueue->run();
        } catch (\Throwable $e) {
            $this->logger->error(sprintf('Ordo_Automation: a segment blast run failed: %s', $e->getMessage()));
        }
    }

    /**
     * @return array<string, mixed> the decoded context's string keys (a context is always a
     *   key => value map, see CampaignDispatcher::dispatch())
     */
    private function contextOf(mixed $rawContext): array
    {
        $context = [];
        foreach (is_array($rawContext) ? $rawContext : [] as $key => $value) {
            $context[(string) $key] = $value;
        }

        return $context;
    }

    /**
     * @param array<string, mixed> $context
     * @param string $message the single-context message to dead-letter on failure, so a retry
     *   re-runs only this context, not the rest of a batch
     */
    private function dispatchOne(string $triggerEvent, array $context, string $message, bool $fromBulk): void
    {
        // See CampaignDispatchPublisher's class doc: a campaign action running inside this
        // dispatch() call (e.g. add_tag) can itself trigger a new publish() back onto this same
        // topic/queue — flagging that window is what makes CampaignDispatchPublisher buffer such
        // a publish until this message's dispatch is done, instead of re-entering it.
        $this->dispatchGuard->setConsuming(true);
        try {
            $this->campaignDispatcher->dispatch($triggerEvent, $context);
        } catch (\Throwable $e) {
            $this->deadLetter($message, $triggerEvent, $e);
        } finally {
            $this->dispatchGuard->setConsuming(false);
            $customerId = $context['customer_id'] ?? null;
            if (is_numeric($customerId)) {
                $this->loadedCustomerReleaser->release((int) $customerId);
            }
            $this->flushChainedPublishes($fromBulk);
        }
    }

    private function flushChainedPublishes(bool $fromBulk): void
    {
        try {
            $this->campaignDispatchPublisher->flushDeferred($fromBulk);
        } catch (\Throwable $e) {
            $this->logger->error(sprintf(
                'Ordo_Automation: failed to publish chained campaign triggers: %s',
                $e->getMessage()
            ));
        }
    }

    private function deadLetter(string $message, ?string $triggerEvent, \Throwable $e): void
    {
        $this->logger->error(sprintf(
            'Ordo_Automation: campaign dispatch failed, dead-lettering: %s',
            $e->getMessage()
        ));

        try {
            $deadLetter = $this->deadLetterFactory->create();
            $deadLetter->setTriggerEvent($triggerEvent);
            $deadLetter->setMessage($message);
            $deadLetter->setError($e->getMessage());
            $this->deadLetterResource->save($deadLetter);
        } catch (\Throwable $persistError) {
            // A DB hiccup persisting the dead letter must not crash the consumer or resurface the
            // original exception - it's already logged above.
            $this->logger->error(sprintf(
                'Ordo_Automation: failed to persist campaign dispatch dead letter: %s',
                $persistError->getMessage()
            ));
        }
    }
}
