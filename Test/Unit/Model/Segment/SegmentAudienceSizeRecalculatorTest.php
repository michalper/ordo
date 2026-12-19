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
use Ordo\Automation\Model\Segment\SegmentAudienceSizeRecalculator;
use Ordo\Automation\Model\Segment\SegmentMemberResolver;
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

    /** @var string[] */
    private array $calls = [];

    protected function setUp(): void
    {
        $this->recountState = $this->createMock(AudienceSizeRecountState::class);
        $this->resolver = $this->createMock(SegmentMemberResolver::class);
        $this->historyResource = $this->createMock(SegmentAudienceSizeHistoryResource::class);
        $this->historyEntry = $this->createMock(SegmentAudienceSizeHistory::class);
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
            static function (int $segmentId, int $size, string $now) use (&$stored): void {
                $stored[] = [$segmentId, $size, $now];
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
        $this->recountState->expects(self::once())->method('storeAndRelease')->with(8, 2, self::NOW);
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
        $this->recountState->method('claimQueued')->willReturn(true);
        $this->recountState->method('getStatus')->willReturn(null);
        $this->resolver->method('getMatchingCustomerIds')->willReturn([]);
        $this->historyResource->expects(self::once())->method('save');

        self::assertSame(0, $this->makeRecalculator([])->recalculateQueued(7));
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
        $dateTime->method('gmtDate')->willReturn(self::NOW);

        $historyFactory = $this->createStub(SegmentAudienceSizeHistoryFactory::class);
        $historyFactory->method('create')->willReturn($this->historyEntry);

        return new SegmentAudienceSizeRecalculator(
            $collectionFactory,
            $this->resolver,
            $dateTime,
            $historyFactory,
            $this->historyResource,
            $this->recountState
        );
    }
}
