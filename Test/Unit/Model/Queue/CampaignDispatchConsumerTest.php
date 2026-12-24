<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\Queue;

use Magento\Framework\MessageQueue\PublisherInterface;
use Magento\Framework\Serialize\SerializerInterface;
use Ordo\Automation\Model\CampaignDispatchDeadLetter;
use Ordo\Automation\Model\CampaignDispatchDeadLetterFactory;
use Ordo\Automation\Model\CampaignDispatcher;
use Ordo\Automation\Model\Queue\CampaignDispatchConsumer;
use Ordo\Automation\Model\Queue\CampaignDispatchGuard;
use Ordo\Automation\Model\Queue\CampaignDispatchPublisher;
use Ordo\Automation\Model\Queue\LoadedCustomerReleaser;
use Ordo\Automation\Model\Queue\SegmentBlastQueue;
use Ordo\Automation\Model\ResourceModel\CampaignDispatchDeadLetter as CampaignDispatchDeadLetterResource;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class CampaignDispatchConsumerTest extends TestCase
{
    private CampaignDispatchDeadLetterFactory $deadLetterFactory;
    private CampaignDispatchDeadLetterResource $deadLetterResource;
    private LoadedCustomerReleaser $loadedCustomerReleaser;

    protected function setUp(): void
    {
        $this->deadLetterFactory = $this->createStub(CampaignDispatchDeadLetterFactory::class);
        $this->deadLetterFactory->method('create')->willReturn($this->createStub(CampaignDispatchDeadLetter::class));
        $this->deadLetterResource = $this->createStub(CampaignDispatchDeadLetterResource::class);
        $this->loadedCustomerReleaser = $this->createStub(LoadedCustomerReleaser::class);
    }

    private function makeConsumer(
        CampaignDispatcher $dispatcher,
        SerializerInterface $serializer,
        LoggerInterface $logger,
        CampaignDispatchGuard $dispatchGuard,
        ?CampaignDispatchPublisher $campaignDispatchPublisher = null,
        ?SegmentBlastQueue $segmentBlastQueue = null
    ): CampaignDispatchConsumer {
        return new CampaignDispatchConsumer(
            $dispatcher,
            $serializer,
            $logger,
            $dispatchGuard,
            $this->deadLetterFactory,
            $this->deadLetterResource,
            $campaignDispatchPublisher ?? $this->createStub(CampaignDispatchPublisher::class),
            $this->loadedCustomerReleaser,
            $segmentBlastQueue ?? $this->createStub(SegmentBlastQueue::class)
        );
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteDecodesMessageAndDispatches(): void
    {
        $dispatcher = $this->createMock(CampaignDispatcher::class);
        $serializer = $this->createMock(SerializerInterface::class);
        $logger = $this->createMock(LoggerInterface::class);
        $dispatchGuard = new CampaignDispatchGuard();

        $serializer->method('unserialize')->willReturnMap([
            ['raw-message', [
                'trigger_event' => 'order_placed',
                'context' => ['customer_id' => 42],
            ]],
        ]);

        $dispatcher->expects(self::once())->method('dispatch')->with('order_placed', ['customer_id' => 42]);
        $logger->expects(self::never())->method('error');

        $this->makeConsumer($dispatcher, $serializer, $logger, $dispatchGuard)->execute('raw-message');
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteLogsAndSkipsDispatchWhenTriggerEventMissing(): void
    {
        $dispatcher = $this->createMock(CampaignDispatcher::class);
        $serializer = $this->createMock(SerializerInterface::class);
        $logger = $this->createMock(LoggerInterface::class);
        $dispatchGuard = new CampaignDispatchGuard();

        $serializer->method('unserialize')->willReturn(['context' => []]);

        $dispatcher->expects(self::never())->method('dispatch');
        $logger->expects(self::once())->method('error');

        $this->makeConsumer($dispatcher, $serializer, $logger, $dispatchGuard)->execute('raw-message');
    }

    /**
     * The whole point of CampaignDispatchGuard — see CampaignDispatchPublisher's class doc for
     * the real-CI self-deadlock this prevents. Confirms the flag is actually true for the
     * duration of dispatch() (asserted from inside the mocked dispatch() call itself) and false
     * again once execute() returns, success or not.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testFlagsDispatchGuardForTheDurationOfDispatchOnly(): void
    {
        $dispatcher = $this->createMock(CampaignDispatcher::class);
        $serializer = $this->createMock(SerializerInterface::class);
        $logger = $this->createMock(LoggerInterface::class);
        $dispatchGuard = new CampaignDispatchGuard();

        $serializer->method('unserialize')->willReturn([
            'trigger_event' => 'order_placed',
            'context' => [],
        ]);

        self::assertFalse($dispatchGuard->isConsuming());

        $dispatcher->expects(self::once())->method('dispatch')
            ->willReturnCallback(function () use ($dispatchGuard): void {
                self::assertTrue($dispatchGuard->isConsuming());
            });

        $this->makeConsumer($dispatcher, $serializer, $logger, $dispatchGuard)->execute('raw-message');

        self::assertFalse($dispatchGuard->isConsuming());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteDeadLettersAnUndecodableMessageInsteadOfThrowing(): void
    {
        $dispatcher = $this->createMock(CampaignDispatcher::class);
        $serializer = $this->createMock(SerializerInterface::class);
        $logger = $this->createMock(LoggerInterface::class);
        $dispatchGuard = new CampaignDispatchGuard();

        $serializer->method('unserialize')->willThrowException(new \InvalidArgumentException('bad json'));
        $dispatcher->expects(self::never())->method('dispatch');
        $logger->expects(self::once())->method('error');

        $deadLetter = $this->createMock(CampaignDispatchDeadLetter::class);
        $deadLetter->expects(self::once())->method('setTriggerEvent')->with(null);
        $deadLetter->expects(self::once())->method('setMessage')->with('raw-message');
        $deadLetter->expects(self::once())->method('setError')->with('bad json');
        $this->deadLetterFactory = $this->createStub(CampaignDispatchDeadLetterFactory::class);
        $this->deadLetterFactory->method('create')->willReturn($deadLetter);
        $this->deadLetterResource = $this->createMock(CampaignDispatchDeadLetterResource::class);
        $this->deadLetterResource->expects(self::once())->method('save')->with($deadLetter);

        $this->makeConsumer($dispatcher, $serializer, $logger, $dispatchGuard)->execute('raw-message');
    }

    /**
     * A publishMany() message: every context is dispatched on its own. One failing context is
     * dead-lettered as a single-context message (so a retry re-runs only that customer) and the
     * rest still go through; chained publishes are flushed after each context.
     */
    public function testExecuteDispatchesEveryContextOfABatchAndDeadLettersOnlyTheFailingOne(): void
    {
        $serializer = $this->createStub(SerializerInterface::class);
        $serializer->method('unserialize')->willReturn([
            'trigger_event' => 'tag_added',
            'contexts' => [
                ['customer_id' => 1, 'tag' => 'vip'],
                ['customer_id' => 2, 'tag' => 'vip'],
                ['customer_id' => 3, 'tag' => 'vip'],
            ],
        ]);
        $serializer->method('serialize')->willReturnCallback(
            static fn (array $data): string => (string) json_encode($data)
        );

        $dispatched = [];
        $dispatchGuard = new CampaignDispatchGuard();
        $dispatcher = $this->createStub(CampaignDispatcher::class);
        $dispatcher->method('dispatch')->willReturnCallback(
            static function (string $trigger, array $context) use (&$dispatched, $dispatchGuard): void {
                self::assertSame('tag_added', $trigger);
                self::assertTrue($dispatchGuard->isConsuming());
                $dispatched[] = $context['customer_id'];
                if ($context['customer_id'] === 2) {
                    throw new \RuntimeException('boom');
                }
            }
        );

        $deadLetter = $this->createMock(CampaignDispatchDeadLetter::class);
        $deadLetter->expects(self::once())->method('setTriggerEvent')->with('tag_added');
        $deadLetter->expects(self::once())->method('setMessage')
            ->with('{"trigger_event":"tag_added","context":{"customer_id":2,"tag":"vip"}}');
        $this->deadLetterFactory = $this->createStub(CampaignDispatchDeadLetterFactory::class);
        $this->deadLetterFactory->method('create')->willReturn($deadLetter);
        $this->deadLetterResource = $this->createMock(CampaignDispatchDeadLetterResource::class);
        $this->deadLetterResource->expects(self::once())->method('save')->with($deadLetter);

        $publisher = $this->createMock(CampaignDispatchPublisher::class);
        $publisher->expects(self::exactly(3))->method('flushDeferred');

        $logger = $this->createStub(LoggerInterface::class);
        $this->makeConsumer($dispatcher, $serializer, $logger, $dispatchGuard, $publisher)->execute('raw-batch');

        self::assertSame([1, 2, 3], $dispatched);
        self::assertFalse($dispatchGuard->isConsuming());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteDeadLettersWhenDispatchThrowsInsteadOfPropagating(): void
    {
        $dispatcher = $this->createMock(CampaignDispatcher::class);
        $serializer = $this->createMock(SerializerInterface::class);
        $logger = $this->createMock(LoggerInterface::class);
        $dispatchGuard = new CampaignDispatchGuard();

        $serializer->method('unserialize')->willReturn([
            'trigger_event' => 'order_placed',
            'context' => [],
        ]);
        $dispatcher->method('dispatch')->willThrowException(new \RuntimeException('boom'));
        $logger->expects(self::once())->method('error');

        $deadLetter = $this->createMock(CampaignDispatchDeadLetter::class);
        $deadLetter->expects(self::once())->method('setTriggerEvent')->with('order_placed');
        $deadLetter->expects(self::once())->method('setError')->with('boom');
        $this->deadLetterFactory = $this->createStub(CampaignDispatchDeadLetterFactory::class);
        $this->deadLetterFactory->method('create')->willReturn($deadLetter);
        $this->deadLetterResource = $this->createMock(CampaignDispatchDeadLetterResource::class);
        $this->deadLetterResource->expects(self::once())->method('save')->with($deadLetter);

        // Must not throw - the whole point of this test.
        $this->makeConsumer($dispatcher, $serializer, $logger, $dispatchGuard)->execute('raw-message');

        self::assertFalse($dispatchGuard->isConsuming());
    }

    public function testExecuteSwallowsAndLogsWhenPersistingTheDeadLetterItselfFails(): void
    {
        $dispatcher = $this->createStub(CampaignDispatcher::class);
        $serializer = $this->createStub(SerializerInterface::class);
        $logger = $this->createMock(LoggerInterface::class);
        $dispatchGuard = new CampaignDispatchGuard();

        $serializer->method('unserialize')->willReturn([
            'trigger_event' => 'order_placed',
            'context' => [],
        ]);
        $dispatcher->method('dispatch')->willThrowException(new \RuntimeException('boom'));
        // Once for the original dispatch failure, once for the dead-letter persistence failure.
        $logger->expects(self::exactly(2))->method('error');

        $this->deadLetterFactory = $this->createStub(CampaignDispatchDeadLetterFactory::class);
        $this->deadLetterFactory->method('create')->willReturn($this->createStub(CampaignDispatchDeadLetter::class));
        $this->deadLetterResource = $this->createStub(CampaignDispatchDeadLetterResource::class);
        $this->deadLetterResource->method('save')->willThrowException(new \RuntimeException('db down'));

        // Must not throw or resurface the original dispatch exception - a DB hiccup persisting the
        // dead letter is not allowed to crash the consumer.
        $this->makeConsumer($dispatcher, $serializer, $logger, $dispatchGuard)->execute('raw-message');

        self::assertFalse($dispatchGuard->isConsuming());
    }

    /**
     * A trigger caused by this message's own actions (add_tag -> tag_added) is published as soon
     * as the message is done - not held back until the long-lived consumer process exits.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testChainedPublishIsPublishedWhenTheMessageFinishes(): void
    {
        $dispatchGuard = new CampaignDispatchGuard();
        $published = [];
        $queuePublisher = $this->createStub(PublisherInterface::class);
        $queuePublisher->method('publish')->willReturnCallback(
            function (string $topic, string $body) use (&$published): void {
                $published[] = $body;
            }
        );
        $payloadSerializer = $this->createStub(SerializerInterface::class);
        $payloadSerializer->method('serialize')->willReturn('{"trigger_event":"tag_added"}');
        $campaignPublisher = new CampaignDispatchPublisher($queuePublisher, $payloadSerializer, $dispatchGuard);

        $serializer = $this->createStub(SerializerInterface::class);
        $serializer->method('unserialize')->willReturn(['trigger_event' => 'order_placed', 'context' => []]);

        $dispatcher = $this->createMock(CampaignDispatcher::class);
        $dispatcher->expects(self::once())->method('dispatch')->willReturnCallback(
            function () use ($campaignPublisher, &$published): void {
                $campaignPublisher->publish('tag_added', ['customer_id' => 1, 'tag' => 'vip']);
                self::assertSame([], $published, 'Not published while the message is still being consumed.');
            }
        );

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('error');

        $this->makeConsumer($dispatcher, $serializer, $logger, $dispatchGuard, $campaignPublisher)
            ->execute('raw-message');

        self::assertSame(['{"trigger_event":"tag_added"}'], $published);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testChainedPublishesAreFlushedWithTheGuardClearedEvenWhenDispatchThrows(): void
    {
        $dispatchGuard = new CampaignDispatchGuard();
        $serializer = $this->createStub(SerializerInterface::class);
        $serializer->method('unserialize')->willReturn(['trigger_event' => 'order_placed', 'context' => []]);
        $dispatcher = $this->createStub(CampaignDispatcher::class);
        $dispatcher->method('dispatch')->willThrowException(new \RuntimeException('boom'));

        $campaignPublisher = $this->createMock(CampaignDispatchPublisher::class);
        $campaignPublisher->expects(self::once())->method('flushDeferred')->willReturnCallback(
            function () use ($dispatchGuard): void {
                self::assertFalse($dispatchGuard->isConsuming(), 'Flush must run after the guard is cleared.');
            }
        );

        $this->makeConsumer(
            $dispatcher,
            $serializer,
            $this->createStub(LoggerInterface::class),
            $dispatchGuard,
            $campaignPublisher
        )->execute('raw-message');
    }

    public function testFailedChainedPublishIsLoggedNotRethrown(): void
    {
        $serializer = $this->createStub(SerializerInterface::class);
        $serializer->method('unserialize')->willReturn(['trigger_event' => 'order_placed', 'context' => []]);

        $campaignPublisher = $this->createStub(CampaignDispatchPublisher::class);
        $campaignPublisher->method('flushDeferred')->willThrowException(new \RuntimeException('db down'));

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')
            ->with('Ordo_Automation: failed to publish chained campaign triggers: db down');

        $this->makeConsumer(
            $this->createStub(CampaignDispatcher::class),
            $serializer,
            $logger,
            new CampaignDispatchGuard(),
            $campaignPublisher
        )->execute('raw-message');
    }

    /**
     * Only the bulk queue's handler sends chained triggers back to the bulk queue.
     */
    #[DataProvider('handlerProvider')]
    public function testChainedTriggersReturnToTheQueueTheMessageCameFrom(string $handler, bool $fromBulk): void
    {
        $dispatcher = $this->createMock(CampaignDispatcher::class);
        $dispatcher->expects(self::exactly(3))->method('dispatch');
        $serializer = $this->createStub(SerializerInterface::class);
        $serializer->method('serialize')->willReturn('single');
        $serializer->method('unserialize')->willReturnMap([
            ['batch', ['trigger_event' => 'tag_added', 'contexts' => [['customer_id' => 1], ['customer_id' => 2]]]],
            ['one', ['trigger_event' => 'tag_added', 'context' => ['customer_id' => 3]]],
        ]);
        $publisher = $this->createMock(CampaignDispatchPublisher::class);
        $publisher->expects(self::exactly(3))->method('flushDeferred')->with($fromBulk);

        $consumer = $this->makeConsumer(
            $dispatcher,
            $serializer,
            $this->createStub(LoggerInterface::class),
            new CampaignDispatchGuard(),
            $publisher
        );
        $consumer->$handler('batch');
        $consumer->$handler('one');
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function handlerProvider(): array
    {
        return ['main queue' => ['execute', false], 'bulk queue' => ['executeBulk', true]];
    }

    /**
     * A failed dispatch releases its customer too; a visitor-only context has none to release.
     */
    public function testReleasesEachCustomerFromMemoryOnceDispatched(): void
    {
        $dispatcher = $this->createStub(CampaignDispatcher::class);
        $dispatcher->method('dispatch')->willReturnCallback(static function (string $event, array $context): void {
            if (($context['customer_id'] ?? null) === '2') {
                throw new \RuntimeException('boom');
            }
        });
        $serializer = $this->createStub(SerializerInterface::class);
        $serializer->method('serialize')->willReturn('single');
        $serializer->method('unserialize')->willReturn([
            'trigger_event' => 'tag_added',
            'contexts' => [['customer_id' => 1], ['customer_id' => '2'], ['visitor_id' => 'v1']],
        ]);
        $released = [];
        $this->loadedCustomerReleaser->method('release')->willReturnCallback(
            static function (int $customerId) use (&$released): void {
                $released[] = $customerId;
            }
        );

        $this->makeConsumer(
            $dispatcher,
            $serializer,
            $this->createStub(LoggerInterface::class),
            new CampaignDispatchGuard()
        )->execute('batch');

        self::assertSame([1, 2], $released);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testASegmentBlastMessageContinuesTheBlastsAndAFailureOnlyGetsLogged(): void
    {
        $serializer = $this->createStub(SerializerInterface::class);
        $serializer->method('unserialize')->willReturn(['trigger_event' => 'segment_blast']);
        $dispatcher = $this->createMock(CampaignDispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');
        $queue = $this->createMock(SegmentBlastQueue::class);
        $queue->expects(self::exactly(2))->method('run')->willReturnOnConsecutiveCalls(
            null,
            self::throwException(new \RuntimeException('no database'))
        );
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')
            ->with('Ordo_Automation: a segment blast run failed: no database');

        $consumer = $this->makeConsumer(
            $dispatcher,
            $serializer,
            $logger,
            new CampaignDispatchGuard(),
            segmentBlastQueue: $queue
        );
        $consumer->executeBulk('raw-message');
        $consumer->executeBulk('raw-message');
    }
}
