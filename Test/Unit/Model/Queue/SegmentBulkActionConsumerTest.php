<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\Queue;

use Magento\Framework\Serialize\SerializerInterface;
use Ordo\Automation\Api\Campaign\ActionInterface;
use Ordo\Automation\Model\Campaign\Action\BulkActionInterface;
use Ordo\Automation\Model\Campaign\ActionPool;
use Ordo\Automation\Model\Queue\SegmentBulkActionClaimStore;
use Ordo\Automation\Model\Queue\SegmentBulkActionConsumer;
use Ordo\Automation\Model\Queue\SegmentBulkActionPublisher;
use Ordo\Automation\Model\Segment\SegmentMemberResolver;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class SegmentBulkActionConsumerTest extends TestCase
{
    private SerializerInterface $serializer;
    private LoggerInterface $logger;
    private SegmentBulkActionClaimStore $claimStore;
    private SegmentMemberResolver&MockObject $resolver;
    private SegmentBulkActionPublisher&MockObject $publisher;

    /** @var array<int, array{customerId: int, params: array<string, mixed>}> */
    private array $executedWith = [];

    protected function setUp(): void
    {
        $this->serializer = $this->createMock(SerializerInterface::class);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->claimStore = $this->createStub(SegmentBulkActionClaimStore::class);
        $this->claimStore->method('claimBatch')->willReturnCallback(
            static fn (string $batchId, array $customerIds): array => $customerIds
        );
        $this->executedWith = [];
        $this->resolver = $this->createMock(SegmentMemberResolver::class);
        $this->publisher = $this->createMock(SegmentBulkActionPublisher::class);
    }

    private function makeRecordingAction(?callable $onExecute = null): ActionInterface
    {
        $executedWith = &$this->executedWith;

        return new class ($executedWith, $onExecute) implements ActionInterface {
            /**
             * @param array<int, array{customerId: int, params: array<string, mixed>}> $executedWith
             */
            public function __construct(
                private array &$executedWith,
                private readonly mixed $onExecute
            ) {
            }

            public function execute(array &$context, array $params): void
            {
                if ($this->onExecute !== null) {
                    ($this->onExecute)((int) $context['customer_id']);
                }
                $this->executedWith[] = ['customerId' => (int) $context['customer_id'], 'params' => $params];
            }

            public function getParamFields(): array
            {
                return [];
            }
        };
    }

    /**
     * @param array<string, ActionInterface> $actions
     */
    private function makeConsumer(array $actions): SegmentBulkActionConsumer
    {
        return new SegmentBulkActionConsumer(
            new ActionPool($actions),
            $this->serializer,
            $this->logger,
            $this->claimStore,
            $this->resolver,
            $this->publisher
        );
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteRunsThePoolActionForEveryCustomerAndLogsSummary(): void
    {
        $this->serializer->method('unserialize')->willReturn([
            'segment_id' => 5,
            'action_type' => 'add_tag',
            'params' => ['tag' => 'vip'],
            'customer_ids' => [1, 2, 3],
            'batch_id' => 'batch-uuid',
        ]);

        $this->logger->expects(self::never())->method('error');
        $this->logger->expects(self::once())->method('info')->with(
            'Ordo_Automation: applied bulk action "add_tag" to 3/3 segment members.'
        );

        $this->makeConsumer(['add_tag' => $this->makeRecordingAction()])->execute('raw-message');

        self::assertSame([1, 2, 3], array_column($this->executedWith, 'customerId'));
        self::assertSame(['tag' => 'vip'], $this->executedWith[0]['params']);
    }

    /**
     * Regression for the real gap this closes: a failing customer's claim must be rolled back,
     * not left in place - otherwise a redelivery of this exact message (the scenario the claim
     * store exists for) would see them as already claimed and skip them forever, even though the
     * action never actually ran.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteRollsBackTheClaimAndLogsPerCustomerFailureAndContinuesTheLoop(): void
    {
        $this->serializer->method('unserialize')->willReturn([
            'action_type' => 'add_tag',
            'params' => ['tag' => 'vip'],
            'customer_ids' => [1, 2, 3],
            'batch_id' => 'batch-uuid',
        ]);

        $failing = $this->makeRecordingAction(function (int $customerId): void {
            if ($customerId === 2) {
                throw new \RuntimeException('db down');
            }
        });

        $this->claimStore = $this->createMock(SegmentBulkActionClaimStore::class);
        $this->claimStore->method('claimBatch')->willReturn([1, 2, 3]);
        $this->claimStore->expects(self::once())->method('unclaim')->with('batch-uuid', 2);

        $this->logger->expects(self::once())->method('error');
        $this->logger->expects(self::once())->method('info')->with(
            'Ordo_Automation: applied bulk action "add_tag" to 2/3 segment members.'
        );

        $this->makeConsumer(['add_tag' => $failing])->execute('raw-message');
    }

    /**
     * Regression for the real redelivery gap this claim exists to close: a customer already
     * claimed (processed on an earlier, now-redelivered attempt at this exact message) must be
     * skipped entirely - the action must not run for it again, even though it's still in this
     * message's own customer_ids list.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteSkipsACustomerAlreadyClaimedByAnEarlierRedeliveredAttempt(): void
    {
        $this->serializer->method('unserialize')->willReturn([
            'action_type' => 'add_tag',
            'params' => ['tag' => 'vip'],
            'customer_ids' => [1, 2, 3],
            'batch_id' => 'batch-uuid',
        ]);

        $this->claimStore = $this->createMock(SegmentBulkActionClaimStore::class);
        $this->claimStore->expects(self::once())->method('claimBatch')
            ->with('batch-uuid', [1, 2, 3])->willReturn([1, 3]);

        $this->logger->expects(self::once())->method('info')->with(
            'Ordo_Automation: applied bulk action "add_tag" to 2/3 segment members.'
        );

        $this->makeConsumer(['add_tag' => $this->makeRecordingAction()])->execute('raw-message');

        self::assertSame([1, 3], array_column($this->executedWith, 'customerId'));
    }

    /**
     * Regression: the whole 500-customer chunk used to be claimed before any action ran, so a hard
     * worker crash (OOM, kill -9) left every customer claimed and a redelivery skipped all those
     * never reached. Claims must happen in sub-batches of exactly CLAIM_SUB_BATCH_SIZE, each one
     * right before its own customers are processed - never ahead of them.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteClaimsInSubBatchesOfFiftyEachRightBeforeProcessingIt(): void
    {
        $customerIds = range(1, 101);
        $this->serializer->method('unserialize')->willReturn([
            'action_type' => 'add_points',
            'params' => ['points' => 5],
            'customer_ids' => $customerIds,
            'batch_id' => 'batch-uuid',
        ]);

        $events = [];
        $this->claimStore = $this->createStub(SegmentBulkActionClaimStore::class);
        $this->claimStore->method('claimBatch')->willReturnCallback(
            static function (string $batchId, array $ids) use (&$events): array {
                $events[] = 'claim ' . $batchId . ' ' . implode(',', $ids);
                return $ids;
            }
        );

        $action = $this->makeRecordingAction(static function (int $customerId) use (&$events): void {
            $events[] = 'run ' . $customerId;
        });

        $this->logger->expects(self::once())->method('info')->with(
            'Ordo_Automation: applied bulk action "add_points" to 101/101 segment members.'
        );

        $this->makeConsumer(['add_points' => $action])->execute('raw-message');

        $expected = ['claim batch-uuid ' . implode(',', range(1, 50))];
        foreach (range(1, 50) as $id) {
            $expected[] = 'run ' . $id;
        }
        $expected[] = 'claim batch-uuid ' . implode(',', range(51, 100));
        foreach (range(51, 100) as $id) {
            $expected[] = 'run ' . $id;
        }
        $expected[] = 'claim batch-uuid 101';
        $expected[] = 'run 101';

        self::assertSame(50, SegmentBulkActionConsumer::CLAIM_SUB_BATCH_SIZE);
        self::assertSame($expected, $events);
    }

    /**
     * Redelivery after a hard crash: sub-batches already claimed by the crashed attempt come back
     * empty from claimBatch() and are skipped, while every later sub-batch still runs.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteStillProcessesLaterSubBatchesWhenEarlierOnesWereClaimedBeforeACrash(): void
    {
        $this->serializer->method('unserialize')->willReturn([
            'action_type' => 'add_points',
            'params' => ['points' => 5],
            'customer_ids' => range(1, 120),
            'batch_id' => 'batch-uuid',
        ]);

        $this->claimStore = $this->createStub(SegmentBulkActionClaimStore::class);
        $this->claimStore->method('claimBatch')->willReturnCallback(
            static fn (string $batchId, array $ids): array => array_values(
                array_filter($ids, static fn (int $id): bool => $id > 100)
            )
        );

        $this->logger->expects(self::once())->method('info')->with(
            'Ordo_Automation: applied bulk action "add_points" to 20/120 segment members.'
        );

        $this->makeConsumer(['add_points' => $this->makeRecordingAction()])->execute('raw-message');

        self::assertSame(range(101, 120), array_column($this->executedWith, 'customerId'));
    }

    /**
     * An action type the pool doesn't know drops the whole message with one logged error —
     * nothing runs, no per-customer loop, mirroring CampaignDispatcher's fail-closed stance
     * on unknown types.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteDropsTheMessageForAnUnrecognizedActionType(): void
    {
        $this->serializer->method('unserialize')->willReturn([
            'action_type' => 'delete_everything',
            'params' => [],
            'customer_ids' => [1],
            'batch_id' => 'batch-uuid',
        ]);

        $this->logger->expects(self::once())->method('error')->with(
            self::stringContains('unknown action type "delete_everything"')
        );
        $this->logger->expects(self::never())->method('info');

        $this->makeConsumer(['add_tag' => $this->makeRecordingAction()])->execute('raw-message');

        self::assertSame([], $this->executedWith);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteLogsAndSkipsWhenActionTypeMissing(): void
    {
        $this->serializer->method('unserialize')->willReturn([
            'customer_ids' => [1],
            'batch_id' => 'batch-uuid',
        ]);

        $this->logger->expects(self::once())->method('error');

        $this->makeConsumer(['add_tag' => $this->makeRecordingAction()])->execute('raw-message');

        self::assertSame([], $this->executedWith);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteLogsAndSkipsWhenCustomerIdsMissing(): void
    {
        $this->serializer->method('unserialize')->willReturn([
            'action_type' => 'add_tag',
            'customer_ids' => [],
            'batch_id' => 'batch-uuid',
        ]);

        $this->logger->expects(self::once())->method('error');

        $this->makeConsumer(['add_tag' => $this->makeRecordingAction()])->execute('raw-message');

        self::assertSame([], $this->executedWith);
    }

    /**
     * Regression: a message with no batch_id at all (an old, already-in-flight message from
     * before this claim mechanism existed, or a malformed payload) must be dropped rather than
     * run unclaimed - the whole point of this check is that nothing bypasses the claim.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteLogsAndSkipsWhenBatchIdMissing(): void
    {
        $this->serializer->method('unserialize')->willReturn([
            'action_type' => 'add_tag',
            'customer_ids' => [1],
        ]);

        $this->logger->expects(self::once())->method('error');

        $this->makeConsumer(['add_tag' => $this->makeRecordingAction()])->execute('raw-message');

        self::assertSame([], $this->executedWith);
    }

    /**
     * Regression: an undecodable message used to throw uncaught straight out of execute(),
     * before even reaching the per-customer loop (which already has its own try/catch) - must be
     * logged and dropped instead, the same fail-closed shape CampaignDispatchConsumer/
     * VisitorAggregationConsumer already have.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteLogsAndSkipsWhenMessageIsUndecodable(): void
    {
        $this->serializer->method('unserialize')->willThrowException(new \RuntimeException('malformed JSON'));

        $this->logger->expects(self::once())->method('error')->with(self::stringContains('malformed JSON'));

        $this->makeConsumer(['add_tag' => $this->makeRecordingAction()])->execute('raw-message');

        self::assertSame([], $this->executedWith);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteResolvesASegmentRequestAndFansItOutUnderTheSameBatchId(): void
    {
        $this->serializer->method('unserialize')->willReturn([
            'segment_id' => '5',
            'action_type' => 'add_tag',
            'params' => ['tags' => ['vip']],
            'batch_id' => 'batch-uuid',
        ]);
        $this->resolver->expects(self::once())->method('getMatchingCustomerIds')->with(5)->willReturn([4, 8, 15]);
        $this->publisher->expects(self::once())->method('publish')
            ->with(5, 'add_tag', ['tags' => ['vip']], [4, 8, 15], 'batch-uuid');
        $this->logger->expects(self::never())->method('error');
        $this->logger->expects(self::once())->method('info')
            ->with('Ordo_Automation: queued bulk action "add_tag" for 3 member(s) of segment #5.');

        $this->makeConsumer(['add_tag' => $this->makeRecordingAction()])->execute('raw-message');

        self::assertSame([], $this->executedWith);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteDropsASegmentRequestForAnUnknownActionWithoutResolving(): void
    {
        $this->serializer->method('unserialize')->willReturn([
            'segment_id' => 5,
            'action_type' => 'delete_everything',
            'batch_id' => 'batch-uuid',
        ]);
        $this->resolver->expects(self::never())->method('getMatchingCustomerIds');
        $this->publisher->expects(self::never())->method('publish');
        $this->logger->expects(self::once())->method('error');

        $this->makeConsumer(['add_tag' => $this->makeRecordingAction()])->execute('raw-message');
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function invalidSegmentRequestProvider(): array
    {
        return [
            'no segment id' => [['action_type' => 'add_tag', 'batch_id' => 'b']],
            'segment id zero' => [['segment_id' => 0, 'action_type' => 'add_tag', 'batch_id' => 'b']],
            'empty customer list is a chunk, not a segment request' => [
                ['segment_id' => 5, 'customer_ids' => [], 'action_type' => 'add_tag', 'batch_id' => 'b'],
            ],
            'no batch id' => [['segment_id' => 5, 'action_type' => 'add_tag']],
            'no action type' => [['segment_id' => 5, 'batch_id' => 'b']],
        ];
    }

    /**
     * @param array<string, mixed> $message
     */
    #[AllowMockObjectsWithoutExpectations]
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidSegmentRequestProvider')]
    public function testExecuteDropsAnInvalidMessageWithoutResolving(array $message): void
    {
        $this->serializer->method('unserialize')->willReturn($message);
        $this->resolver->expects(self::never())->method('getMatchingCustomerIds');
        $this->publisher->expects(self::never())->method('publish');
        $this->logger->expects(self::once())->method('error')->with(
            'Ordo_Automation: dropped a segment bulk action message with no action_type, customer_ids, or batch_id.'
        );

        $this->makeConsumer(['add_tag' => $this->makeRecordingAction()])->execute('raw-message');
    }

    /**
     * A bulk-capable action gets the claimed customers of each sub-batch in one call; an already
     * claimed customer is left out and a sub-batch with nobody left makes no call.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testBulkCapableActionRunsOncePerSubBatchForTheClaimedCustomersOnly(): void
    {
        $this->serializer->method('unserialize')->willReturn([
            'action_type' => 'add_tag',
            'params' => ['tags' => ['vip']],
            'customer_ids' => range(1, 120),
            'batch_id' => 'b1',
        ]);
        $this->claimStore = $this->createMock(SegmentBulkActionClaimStore::class);
        $this->claimStore->method('claimBatch')->willReturnCallback(
            static fn (string $batchId, array $ids): array => $ids[0] === 51 ? [] : array_slice($ids, 1)
        );
        $this->claimStore->expects(self::never())->method('unclaim');
        $calls = [];
        $action = $this->createMock(BulkActionInterface::class);
        $action->expects(self::never())->method('execute');
        $action->expects(self::exactly(2))->method('executeForCustomers')->willReturnCallback(
            static function (array $ids, array $params) use (&$calls): void {
                $calls[] = [$ids, $params];
            }
        );
        $this->logger->expects(self::once())->method('info')->with(self::stringContains('to 68/120'));

        $this->makeConsumer(['add_tag' => $action])->execute('raw');

        self::assertSame([[range(2, 50), ['tags' => ['vip']]], [range(102, 120), ['tags' => ['vip']]]], $calls);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testFailedBulkCallReleasesItsClaimsAndTheNextSubBatchStillRuns(): void
    {
        $this->serializer->method('unserialize')->willReturn([
            'action_type' => 'add_tag',
            'params' => [],
            'customer_ids' => range(1, 51),
            'batch_id' => 'b1',
        ]);
        $unclaimed = [];
        $this->claimStore->method('unclaim')->willReturnCallback(
            static function (string $batchId, int $customerId) use (&$unclaimed): void {
                $unclaimed[] = $customerId;
            }
        );
        $action = $this->createStub(BulkActionInterface::class);
        $action->method('executeForCustomers')->willReturnCallback(static function (array $ids): void {
            if (count($ids) === 50) {
                throw new \RuntimeException('deadlock');
            }
        });
        $this->logger->expects(self::once())->method('error')
            ->with('Ordo_Automation: failed to apply bulk action "add_tag" to 50 customers: deadlock');
        $this->logger->expects(self::once())->method('info')->with(self::stringContains('to 1/51'));

        $this->makeConsumer(['add_tag' => $action])->execute('raw');

        self::assertSame(range(1, 50), $unclaimed);
    }
}
