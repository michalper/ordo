<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\Queue;

use Magento\Framework\MessageQueue\PublisherInterface;
use Magento\Framework\Serialize\SerializerInterface;
use Ordo\Automation\Model\Queue\CampaignDispatchGuard;
use Ordo\Automation\Model\Queue\CampaignDispatchPublisher;
use PHPUnit\Framework\TestCase;

class CampaignDispatchPublisherTest extends TestCase
{
    public function testPublishSerializesTriggerEventAndContextOntoTheTopic(): void
    {
        $publisher = $this->createMock(PublisherInterface::class);
        $serializer = $this->createMock(SerializerInterface::class);

        $serializer->expects(self::once())
            ->method('serialize')
            ->with(['trigger_event' => 'order_placed', 'context' => ['customer_id' => 42]])
            ->willReturn('{"trigger_event":"order_placed","context":{"customer_id":42}}');

        $publisher->expects(self::once())
            ->method('publish')
            ->with(
                CampaignDispatchPublisher::TOPIC,
                '{"trigger_event":"order_placed","context":{"customer_id":42}}'
            );

        (new CampaignDispatchPublisher($publisher, $serializer, new CampaignDispatchGuard()))
            ->publish('order_placed', ['customer_id' => 42]);
    }

    /**
     * 1001 contexts for one trigger go out as three messages of at most 500 contexts, in order.
     */
    public function testPublishManySendsUpToFiveHundredContextsPerMessage(): void
    {
        $published = [];
        $publisher = $this->createStub(PublisherInterface::class);
        $publisher->method('publish')->willReturnCallback(
            function (string $topic, string $body) use (&$published): void {
                $published[] = [$topic, json_decode($body, true)];
            }
        );
        $serializer = $this->createStub(SerializerInterface::class);
        $serializer->method('serialize')->willReturnCallback(
            static fn (array $data): string => (string) json_encode($data)
        );

        $contexts = array_map(static fn (int $id): array => ['customer_id' => $id, 'tag' => 'vip'], range(1, 1001));

        (new CampaignDispatchPublisher($publisher, $serializer, new CampaignDispatchGuard()))
            ->publishMany('tag_added', $contexts);

        self::assertSame([CampaignDispatchPublisher::BULK_TOPIC], array_values(array_unique(array_column($published, 0))));
        $bodies = array_column($published, 1);
        self::assertSame(['tag_added'], array_values(array_unique(array_column($bodies, 'trigger_event'))));
        self::assertSame([500, 500, 1], array_map(static fn (array $b): int => count($b['contexts']), $bodies));
        self::assertSame($contexts, array_merge(...array_column($bodies, 'contexts')));
    }

    public function testPublishManyWhileConsumingIsBufferedUntilFlushed(): void
    {
        $publisher = $this->createMock(PublisherInterface::class);
        $serializer = $this->createStub(SerializerInterface::class);
        $serializer->method('serialize')->willReturn('batch');
        $guard = new CampaignDispatchGuard();
        $guard->setConsuming(true);

        $campaignDispatchPublisher = new CampaignDispatchPublisher($publisher, $serializer, $guard);

        $publisher->expects(self::once())->method('publish')->with(CampaignDispatchPublisher::BULK_TOPIC, 'batch');
        $campaignDispatchPublisher->publishMany('tag_added', [['customer_id' => 1, 'tag' => 'vip']]);
        $guard->setConsuming(false);
        $campaignDispatchPublisher->flushDeferred();
    }

    /**
     * A campaign action (e.g. add_tag) can itself trigger a new publish() to this exact same
     * topic/queue while CampaignDispatchConsumer is still consuming the message that ran it (see
     * the class doc). In that window publish() buffers instead of publishing; flushDeferred(),
     * which the consumer calls once the message is done, publishes the buffer in order.
     */
    public function testPublishWhileConsumingIsBufferedUntilFlushed(): void
    {
        $published = [];
        $publisher = $this->createStub(PublisherInterface::class);
        $publisher->method('publish')->willReturnCallback(
            function (string $topic, string $body) use (&$published): void {
                $published[] = [$topic, $body];
            }
        );
        $serializer = $this->createStub(SerializerInterface::class);
        $serializer->method('serialize')->willReturnCallback(
            static fn (array $data): string => (string) json_encode($data)
        );
        $dispatchGuard = new CampaignDispatchGuard();
        $campaignPublisher = new CampaignDispatchPublisher($publisher, $serializer, $dispatchGuard);

        $dispatchGuard->setConsuming(true);
        $campaignPublisher->publish('tag_added', ['customer_id' => 1, 'tag' => 'vip']);
        $campaignPublisher->publish('tag_added', ['customer_id' => 1, 'tag' => 'loyal']);
        $dispatchGuard->setConsuming(false);

        self::assertSame([], $published, 'Nothing may be published while the message is being consumed.');

        $campaignPublisher->flushDeferred();

        self::assertSame([
            [
                CampaignDispatchPublisher::TOPIC,
                '{"trigger_event":"tag_added","context":{"customer_id":1,"tag":"vip"}}',
            ],
            [
                CampaignDispatchPublisher::TOPIC,
                '{"trigger_event":"tag_added","context":{"customer_id":1,"tag":"loyal"}}',
            ],
        ], $published);

        $campaignPublisher->flushDeferred();
        self::assertCount(2, $published, 'A second flush must not publish the same payloads again.');
    }

    /**
     * What a bulk message's own actions trigger stays on the bulk queue: 50k chained tag_added
     * messages on the main queue would hold back order_placed just the same.
     */
    public function testFlushAfterABulkMessagePublishesToTheBulkQueue(): void
    {
        $publisher = $this->createMock(PublisherInterface::class);
        $publisher->expects(self::once())->method('publish')
            ->with(CampaignDispatchPublisher::BULK_TOPIC, 'chained');
        $serializer = $this->createStub(SerializerInterface::class);
        $serializer->method('serialize')->willReturn('chained');
        $guard = new CampaignDispatchGuard();
        $campaignPublisher = new CampaignDispatchPublisher($publisher, $serializer, $guard);

        $guard->setConsuming(true);
        $campaignPublisher->publish('tag_added', ['customer_id' => 1]);
        $guard->setConsuming(false);
        $campaignPublisher->flushDeferred(true);
    }

    /**
     * The buffer is emptied before publishing, so a publish that fails part-way does not resend
     * the same payload with the next message's flush.
     */
    public function testFailedFlushDoesNotResendThePayloadOnTheNextFlush(): void
    {
        $publisher = $this->createMock(PublisherInterface::class);
        $publisher->expects(self::once())->method('publish')
            ->willThrowException(new \RuntimeException('db down'));
        $serializer = $this->createStub(SerializerInterface::class);
        $serializer->method('serialize')->willReturn('{"trigger_event":"tag_added"}');
        $dispatchGuard = new CampaignDispatchGuard();
        $campaignPublisher = new CampaignDispatchPublisher($publisher, $serializer, $dispatchGuard);

        $dispatchGuard->setConsuming(true);
        $campaignPublisher->publish('tag_added', ['customer_id' => 1]);
        $dispatchGuard->setConsuming(false);

        try {
            $campaignPublisher->flushDeferred();
            self::fail('The publish failure must reach the caller.');
        } catch (\RuntimeException $e) {
            self::assertSame('db down', $e->getMessage());
        }

        $campaignPublisher->flushDeferred();
    }
}
