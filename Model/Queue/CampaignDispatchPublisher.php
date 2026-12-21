<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Queue;

use Magento\Framework\MessageQueue\PublisherInterface;
use Magento\Framework\Serialize\SerializerInterface;

/**
 * The only thing a trigger observer does now: hand off "here's what just happened" to the
 * queue and return immediately. CampaignDispatchConsumer picks the message up (via cron-run
 * consumers on this install's DB queue driver — see AGENTS.md) and does the actual
 * condition/action work, so a checkout or registration request never waits on campaign logic.
 *
 * A campaign action can itself cause a new dispatch — e.g. add_tag fires
 * "ordo_customer_tag_added", which DispatchTagAddedCampaigns turns right back into a
 * publish('tag_added', ...) call on this exact same topic/queue, from inside
 * CampaignDispatchConsumer::execute() while it's still consuming the message that triggered it.
 * That's a second INSERT into a queue a still-open consumer transaction already touches —
 * defensively deferred rather than risking lock contention with it, even though a real CI
 * investigation (queue_message_status ending at status 4 = COMPLETE, per
 * Magento\MysqlMq\Model\QueueManagement — not a deadlock) later showed the dispatch chain itself
 * completes fine either way. CampaignDispatchConsumer flags CampaignDispatchGuard around its
 * dispatch() call; a publish() that happens while that flag is set is buffered here, and the
 * consumer calls flushDeferred() once that message's dispatch has finished — a normal
 * (non-reentrant) publish from an HTTP request observer is completely unaffected and stays
 * immediate.
 *
 * The buffer is flushed per message, not at process shutdown: the consumer is a long-lived
 * process (thousands of messages per run), so a shutdown-time publish held every chained trigger
 * back until the process exited, lost them all on a crash or kill, and grew with every message.
 */
class CampaignDispatchPublisher
{
    public const TOPIC = 'ordo.automation.campaign.dispatch';

    /**
     * Contexts per message in publishMany(). One DB-queue publish costs ~11 ms, so a bulk tag on
     * 50k customers spent ~9 minutes publishing one message each; 500 per message keeps a
     * message small enough to consume in one go.
     */
    public const int BATCH_SIZE = 500;

    /**
     * Payloads published while a message was being consumed, waiting for flushDeferred().
     *
     * @var array<int, string|bool> SerializerInterface::serialize()'s own return type
     */
    private array $deferredPayloads = [];

    public function __construct(
        private readonly PublisherInterface $publisher,
        private readonly SerializerInterface $serializer,
        private readonly CampaignDispatchGuard $dispatchGuard
    ) {
    }

    /**
     * @param array<string, mixed> $context
     */
    public function publish(string $triggerEvent, array $context): void
    {
        $this->publishPayload($this->serializer->serialize([
            'trigger_event' => $triggerEvent,
            'context' => $context,
        ]));
    }

    /**
     * Same trigger for many contexts (e.g. one tag added to many customers): BATCH_SIZE contexts
     * per message instead of one message each. CampaignDispatchConsumer dispatches them one by
     * one, exactly as if each had been published on its own.
     *
     * @param array<int, array<string, mixed>> $contexts
     */
    public function publishMany(string $triggerEvent, array $contexts): void
    {
        foreach (array_chunk($contexts, self::BATCH_SIZE) as $chunk) {
            $this->publishPayload($this->serializer->serialize([
                'trigger_event' => $triggerEvent,
                'contexts' => $chunk,
            ]));
        }
    }

    private function publishPayload(string|bool $payload): void
    {
        if ($this->dispatchGuard->isConsuming()) {
            $this->deferredPayloads[] = $payload;
            return;
        }

        $this->publisher->publish(self::TOPIC, $payload);
    }

    /**
     * Publishes everything buffered while the current message was being consumed. The buffer is
     * emptied before publishing, so a failure part-way never re-publishes the same payload with
     * the next message.
     */
    public function flushDeferred(): void
    {
        $payloads = $this->deferredPayloads;
        $this->deferredPayloads = [];

        foreach ($payloads as $payload) {
            $this->publisher->publish(self::TOPIC, $payload);
        }
    }
}
