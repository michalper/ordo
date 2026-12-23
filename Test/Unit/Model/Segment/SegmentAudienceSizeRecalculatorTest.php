<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\Segment;

use Magento\Framework\Stdlib\DateTime\DateTime;
use Ordo\Automation\Model\ResourceModel\Segment\Collection as SegmentCollection;
use Ordo\Automation\Model\ResourceModel\Segment\CollectionFactory as SegmentCollectionFactory;
use Ordo\Automation\Model\ResourceModel\Segment\SegmentAudienceSizeHistory as SegmentAudienceSizeHistoryResource;
use Ordo\Automation\Model\Segment\AudienceSizeRecountState;
use Ordo\Automation\Model\Segment\SegmentAudienceSizeHistory;
use Ordo\Automation\Model\Segment\SegmentAudienceSizeHistoryFactory;
use Ordo\Automation\Model\Segment\MembershipChangePublisher;
use Ordo\Automation\Model\Segment\SegmentAudienceSizeRecalculator;
use Ordo\Automation\Model\Segment\SegmentMemberResolver;
use Ordo\Automation\Model\Segment\SegmentMemberStore;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class SegmentAudienceSizeRecalculatorTest extends TestCase
{
    private const string NOW = '2026-01-01 00:00:00';

    private AudienceSizeRecountState&MockObject $recountState;
    private SegmentMemberResolver&MockObject $resolver;
    private SegmentAudienceSizeHistoryResource&MockObject $historyResource;
    private SegmentAudienceSizeHistory&MockObject $historyEntry;
    private SegmentMemberStore&MockObject $memberStore;
    private MembershipChangePublisher&MockObject $changePublisher;

    /** @var string[] */
    private array $calls = [];

    protected function setUp(): void
    {
        $this->recountState = $this->createMock(AudienceSizeRecountState::class);
        $this->recountState->method('getDefinition')->willReturn('conditions');
        $this->resolver = $this->createMock(SegmentMemberResolver::class);
        $this->historyResource = $this->createMock(SegmentAudienceSizeHistoryResource::class);
        $this->historyEntry = $this->createMock(SegmentAudienceSizeHistory::class);
        $this->memberStore = $this->createMock(SegmentMemberStore::class);
        $this->changePublisher = $this->createMock(MembershipChangePublisher::class);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testRecalculateAllCountsOnlyTheSegmentsItClaimsInsideOneResolverBatch(): void
    {
        $this->resolver->expects(self::once())->method('beginBatch')->willReturnCallback(function (): void {
            $this->calls[] = 'begin';
        });
        $this->resolver->expects(self::once())->method('endBatch')->willReturnCallback(function (): void {
            $this->calls[] = 'end';
        });
        $this->recountState->method('claimForCron')->willReturnMap([[1, true], [2, false], [3, true]]);
        $this->recountState->method('getStatus')->willReturn(['status' => 'running', 'size' => null, 'computed_at' => null]);
        $this->resolver->method('getMatchingCustomerIds')->willReturnCallback(function (int $segmentId): array {
            $this->calls[] = 'resolve ' . $segmentId;

            return $segmentId === 1 ? [10, 11, 12] : [30];
        });
        $stored = [];
        $this->recountState->expects(self::exactly(2))->method('storeAndRelease')->willReturnCallback(
            static function (int $segmentId, string $definition, int $size, string $now) use (&$stored): bool {
                $stored[] = [$segmentId, $size, $now];

                return true;
            }
        );

        self::assertSame(2, $this->makeRecalculator(['1', '2', '3'])->recalculateAll());
        self::assertSame([[1, 3, self::NOW], [3, 1, self::NOW]], $stored);
        self::assertSame(['begin', 'resolve 1', 'resolve 3', 'end'], $this->calls);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testRecalculateAllEndsTheResolverBatchEvenWhenACountThrows(): void
    {
        $this->recountState->method('claimForCron')->willReturn(true);
        $this->resolver->method('getMatchingCustomerIds')->willThrowException(new \RuntimeException('db gone'));
        $this->resolver->expects(self::once())->method('endBatch');
        $this->recountState->expects(self::once())->method('release')->with(1);

        $this->expectException(\RuntimeException::class);
        $this->makeRecalculator([1])->recalculateAll();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testRecalculateQueuedDoesNothingWhenTheSegmentIsNotQueued(): void
    {
        $this->recountState->expects(self::once())->method('claimQueued')->with(8)->willReturn(false);
        $this->resolver->expects(self::never())->method('getMatchingCustomerIds');
        $this->recountState->expects(self::never())->method('storeAndRelease');

        self::assertNull($this->makeRecalculator([])->recalculateQueued(8));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testRecalculateQueuedCountsStoresAndReturnsTheSize(): void
    {
        $this->recountState->expects(self::once())->method('claimQueued')->with(8)->willReturn(true);
        $this->recountState->method('getStatus')->with(8)->willReturn(['status' => 'running', 'size' => 1, 'computed_at' => 'x']);
        $this->resolver->expects(self::once())->method('getMatchingCustomerIds')->with(8)->willReturn([4, 5]);
        $this->recountState->expects(self::once())->method('storeAndRelease')->with(8, 'conditions', 2, self::NOW)->willReturn(true);
        $this->recountState->expects(self::never())->method('release');

        self::assertSame(2, $this->makeRecalculator([])->recalculateQueued(8));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testRecalculateQueuedReleasesTheSegmentAndRethrowsWhenCountingFails(): void
    {
        $this->recountState->method('claimQueued')->willReturn(true);
        $this->resolver->method('getMatchingCustomerIds')->willThrowException(new \RuntimeException('boom'));
        $this->recountState->expects(self::never())->method('storeAndRelease');
        $this->recountState->expects(self::once())->method('release')->with(8);
        $this->historyResource->expects(self::never())->method('save');

        $this->expectExceptionMessage('boom');
        $this->makeRecalculator([])->recalculateQueued(8);
    }

    /**
     * @return array<string, array{0: int|null, 1: bool}>
     */
    public static function previousSizeProvider(): array
    {
        return [
            'never computed before' => [null, true],
            'same size' => [3, false],
            'size changed' => [2, true],
        ];
    }

    #[DataProvider('previousSizeProvider')]
    #[AllowMockObjectsWithoutExpectations]
    public function testAHistoryRowIsWrittenOnlyWhenTheSizeChanged(?int $previousSize, bool $expectHistory): void
    {
        $this->recountState->method('storeAndRelease')->willReturn(true);
        $this->recountState->method('claimQueued')->willReturn(true);
        $this->recountState->method('getStatus')->willReturn(['status' => 'running', 'size' => $previousSize, 'computed_at' => null]);
        $this->resolver->method('getMatchingCustomerIds')->willReturn([1, 2, 3]);

        $this->historyEntry->expects($expectHistory ? self::once() : self::never())->method('setSegmentId')->with(7);
        $this->historyEntry->expects($expectHistory ? self::once() : self::never())->method('setAudienceSize')->with(3);
        $this->historyEntry->expects($expectHistory ? self::once() : self::never())->method('setComputedAt')->with(self::NOW);
        $this->historyResource->expects($expectHistory ? self::once() : self::never())->method('save')->with($this->historyEntry);

        self::assertSame(3, $this->makeRecalculator([])->recalculateQueued(7));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testAMissingStatusRowCountsAsNeverComputed(): void
    {
        $this->recountState->method('storeAndRelease')->willReturn(true);
        $this->recountState->method('claimQueued')->willReturn(true);
        $this->recountState->method('getStatus')->willReturn(null);
        $this->resolver->method('getMatchingCustomerIds')->willReturn([]);
        $this->historyResource->expects(self::once())->method('save');

        self::assertSame(0, $this->makeRecalculator([])->recalculateQueued(7));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testARecountWritesTheResolvedMembersBeforeReleasingTheSegment(): void
    {
        $calls = [];
        $this->recountState->method('claimQueued')->willReturn(true);
        $this->resolver->method('getMatchingCustomerIds')->willReturn([4, 5]);
        $this->memberStore->expects(self::once())->method('replace')->with(8, [4, 5])
            ->willReturnCallback(static function () use (&$calls): array {
                $calls[] = 'members';

                return ['joined' => [], 'left' => []];
            });
        $this->recountState->method('storeAndRelease')->willReturnCallback(static function () use (&$calls): bool {
            $calls[] = 'release';

            return true;
        });

        self::assertSame(2, $this->makeRecalculator([])->recalculateQueued(8));
        self::assertSame(['members', 'release'], $calls);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCampaignsHearAboutChangesOnlyWhenThereWasAListToCompareWith(): void
    {
        $this->recountState->method('storeAndRelease')->willReturn(true);
        $changes = ['joined' => [5], 'left' => [6]];
        $this->recountState->method('claimQueued')->willReturn(true);
        $this->resolver->method('getMatchingCustomerIds')->willReturn([4, 5]);
        $this->memberStore->method('getComputedAt')->willReturnMap([[8, self::NOW], [9, null]]);
        $this->memberStore->method('replace')->willReturn($changes);
        $this->changePublisher->expects(self::once())->method('publish')->with(8, $changes);

        $recalculator = $this->makeRecalculator([]);
        $recalculator->recalculateQueued(8);
        $recalculator->recalculateQueued(9);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testAFailedMembershipWriteReleasesTheSegmentWithoutStoringTheCount(): void
    {
        $this->recountState->method('claimQueued')->willReturn(true);
        $this->resolver->method('getMatchingCustomerIds')->willReturn([4]);
        $this->memberStore->method('replace')->willThrowException(new \RuntimeException('deadlock'));
        $this->recountState->expects(self::never())->method('storeAndRelease');
        $this->recountState->expects(self::once())->method('release')->with(8);

        $this->expectExceptionMessage('deadlock');
        $this->makeRecalculator([])->recalculateQueued(8);
    }

    /**
     * NOW is 2026-01-01 00:00:00, so with a one-hour limit anything at or after 23:00:00 the day
     * before is fresh.
     *
     * @return array<string, array{0: string}>
     */
    public static function freshMembershipProvider(): array
    {
        return [
            'exactly an hour old' => ['2025-12-31 23:00:00'],
            'a minute old' => ['2025-12-31 23:59:00'],
        ];
    }

    #[DataProvider('freshMembershipProvider')]
    #[AllowMockObjectsWithoutExpectations]
    public function testRefreshMembershipLeavesFreshMembershipAlone(string $computedAt): void
    {
        $this->memberStore->method('getComputedAt')->with(3)->willReturn($computedAt);
        $this->recountState->expects(self::never())->method('claimForCron');
        $this->resolver->expects(self::never())->method('getMatchingCustomerIds');

        self::assertTrue($this->makeRecalculator([])->refreshMembershipIfOlderThan(3, 3600));
    }

    /**
     * @return array<string, array{0: string|null}>
     */
    public static function staleMembershipProvider(): array
    {
        return [
            'a second over an hour old' => ['2025-12-31 22:59:59'],
            'never computed' => [null],
        ];
    }

    #[DataProvider('staleMembershipProvider')]
    #[AllowMockObjectsWithoutExpectations]
    public function testRefreshMembershipRecountsStaleMembershipUnderTheCronLock(?string $computedAt): void
    {
        $this->memberStore->method('getComputedAt')->willReturn($computedAt);
        $this->recountState->expects(self::once())->method('claimForCron')->with(3)->willReturn(true);
        $this->resolver->expects(self::once())->method('getMatchingCustomerIds')->with(3)->willReturn([9]);
        $this->memberStore->expects(self::once())->method('replace')->with(3, [9]);
        $this->recountState->expects(self::once())->method('storeAndRelease')->with(3, 'conditions', 1, self::NOW)->willReturn(true);

        self::assertTrue($this->makeRecalculator([])->refreshMembershipIfOlderThan(3, 3600));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testRefreshMembershipReportsStaleWhenAnotherRecountHoldsTheSegment(): void
    {
        $this->memberStore->method('getComputedAt')->willReturn(null);
        $this->recountState->method('claimForCron')->willReturn(false);
        $this->resolver->expects(self::never())->method('getMatchingCustomerIds');

        self::assertFalse($this->makeRecalculator([])->refreshMembershipIfOlderThan(3, 3600));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testASegmentEditedDuringTheCountIsCountedAgainAndCampaignsHearNothing(): void
    {
        $this->recountState->method('claimQueued')->willReturn(true);
        $this->resolver->expects(self::exactly(2))->method('getMatchingCustomerIds')->with(8)
            ->willReturnOnConsecutiveCalls([4], [5, 6]);
        // There was a list for the old conditions; the edit cleared it.
        $this->memberStore->method('getComputedAt')->willReturnOnConsecutiveCalls(self::NOW, null);
        $this->memberStore->method('replace')->willReturn(['joined' => [5, 6], 'left' => [4]]);
        $stored = [];
        $this->recountState->method('storeAndRelease')->willReturnCallback(
            static function (int $segmentId, string $definition, int $size) use (&$stored): bool {
                $stored[] = $size;

                return count($stored) === 2;
            }
        );
        $this->recountState->expects(self::never())->method('release');
        $this->changePublisher->expects(self::never())->method('publish');

        self::assertSame(2, $this->makeRecalculator([])->recalculateQueued(8));
        self::assertSame([1, 2], $stored);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testASegmentEditedDuringEveryCountIsLeftForTheNextPass(): void
    {
        $this->recountState->method('claimForCron')->willReturn(true);
        $this->resolver->expects(self::exactly(3))->method('getMatchingCustomerIds')->willReturn([4]);
        $this->memberStore->method('getComputedAt')->willReturn(null);
        $this->recountState->expects(self::exactly(3))->method('storeAndRelease')->willReturn(false);
        $this->recountState->expects(self::once())->method('release')->with(8);
        $this->historyResource->expects(self::never())->method('save');
        $this->changePublisher->expects(self::never())->method('publish');

        self::assertSame(0, $this->makeRecalculator([8])->recalculateAll());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testRefreshMembershipReportsStaleWhenTheSegmentKeepsBeingEdited(): void
    {
        $this->memberStore->method('getComputedAt')->willReturn(null);
        $this->recountState->method('claimForCron')->willReturn(true);
        $this->recountState->method('storeAndRelease')->willReturn(false);

        self::assertFalse($this->makeRecalculator([])->refreshMembershipIfOlderThan(3, 3600));
    }

    /**
     * @param array<int, int|string> $segmentIds
     */
    private function makeRecalculator(array $segmentIds): SegmentAudienceSizeRecalculator
    {
        $collection = $this->createStub(SegmentCollection::class);
        $collection->method('getAllIds')->willReturn($segmentIds);
        $collectionFactory = $this->createStub(SegmentCollectionFactory::class);
        $collectionFactory->method('create')->willReturn($collection);

        $dateTime = $this->createStub(DateTime::class);
        $dateTime->method('gmtTimestamp')->willReturn(strtotime(self::NOW . ' UTC'));
        $dateTime->method('gmtDate')->willReturnCallback(
            static fn ($format = null, $input = null): string => $input === null
                ? self::NOW
                : gmdate('Y-m-d H:i:s', (int) $input)
        );

        $historyFactory = $this->createStub(SegmentAudienceSizeHistoryFactory::class);
        $historyFactory->method('create')->willReturn($this->historyEntry);

        return new SegmentAudienceSizeRecalculator(
            $collectionFactory,
            $this->resolver,
            $dateTime,
            $historyFactory,
            $this->historyResource,
            $this->recountState,
            $this->memberStore,
            $this->changePublisher
        );
    }
}
