<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\Segment;

use Magento\Framework\DataObject;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Ordo\Automation\Api\Data\SegmentInterface;
use Ordo\Automation\Api\SegmentRepositoryInterface;
use Ordo\Automation\Model\Queue\SegmentAudienceSizePublisher;
use Ordo\Automation\Model\ResourceModel\Segment\Collection;
use Ordo\Automation\Model\ResourceModel\Segment\CollectionFactory;
use Ordo\Automation\Model\Segment;
use Ordo\Automation\Model\Segment\SegmentMatcher;
use Ordo\Automation\Model\Segment\SegmentMembership;
use Ordo\Automation\Model\Segment\SegmentMemberStore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SegmentMembershipTest extends TestCase
{
    public function testMembersOfAnEnabledSegmentAreServedFromTheStoredMembershipOnePageAtATime(): void
    {
        $store = $this->createMock(SegmentMemberStore::class);
        $store->method('getComputedAt')->with(5)->willReturn('2026-12-19 10:00:00');
        $store->expects(self::once())->method('fetchCustomerIdsPage')->with(5, 1000, 1)->willReturn([12, 40]);
        $publisher = $this->createMock(SegmentAudienceSizePublisher::class);
        $publisher->expects(self::never())->method('request');

        self::assertSame([12, 40], $this->membership($this->segment(true), $store, $publisher)->getCustomerIds(5));
    }

    /**
     * @return array<string, array{0: int, 1: int, 2: int, 3: int}>
     */
    public static function pagingProvider(): array
    {
        return [
            'as asked' => [200, 3, 200, 3],
            'page size capped at the maximum' => [5001, 1, 5000, 1],
            'maximum page size allowed' => [5000, 2, 5000, 2],
            'page size at least one' => [0, 1, 1, 1],
            'page at least one' => [10, 0, 10, 1],
            'negative page' => [10, -4, 10, 1],
        ];
    }

    #[DataProvider('pagingProvider')]
    public function testPageSizeAndPageAreClampedToTheAllowedRange(
        int $pageSize,
        int $currentPage,
        int $expectedPageSize,
        int $expectedPage
    ): void {
        $store = $this->createMock(SegmentMemberStore::class);
        $store->method('getComputedAt')->willReturn('2026-12-19 10:00:00');
        $store->expects(self::once())->method('fetchCustomerIdsPage')
            ->with(5, $expectedPageSize, $expectedPage)->willReturn([1]);

        self::assertSame([1], $this->membership(
            $this->segment(true),
            $store,
            $this->createStub(SegmentAudienceSizePublisher::class)
        )->getCustomerIds(5, $pageSize, $currentPage));
    }

    public function testASegmentWithoutStoredMembershipQueuesARecountAndAsksToRetry(): void
    {
        $store = $this->createMock(SegmentMemberStore::class);
        $store->method('getComputedAt')->willReturn(null);
        $store->expects(self::never())->method('fetchCustomerIdsPage');
        $publisher = $this->createMock(SegmentAudienceSizePublisher::class);
        $publisher->expects(self::once())->method('request')->with(5);

        try {
            $this->membership($this->segment(true), $store, $publisher)->getCustomerIds(5);
            self::fail('Expected a LocalizedException');
        } catch (LocalizedException $e) {
            self::assertSame(
                'The members of segment 5 have not been calculated yet. The calculation has been'
                . ' started - please try again in a few minutes.',
                $e->getMessage()
            );
        }
    }

    public function testADisabledSegmentHasNoMembers(): void
    {
        $store = $this->createMock(SegmentMemberStore::class);
        $store->expects(self::never())->method('getComputedAt');
        $store->expects(self::never())->method('fetchCustomerIdsPage');

        self::assertSame([], $this->membership(
            $this->segment(false),
            $store,
            $this->createStub(SegmentAudienceSizePublisher::class)
        )->getCustomerIds(5));
    }

    public function testAMissingSegmentIsNotFound(): void
    {
        $repository = $this->createStub(SegmentRepositoryInterface::class);
        $repository->method('getById')->willThrowException(new NoSuchEntityException(__('missing')));
        $membership = new SegmentMembership(
            $repository,
            $this->createStub(SegmentMemberStore::class),
            $this->createStub(SegmentAudienceSizePublisher::class),
            $this->createStub(CollectionFactory::class),
            $this->createStub(SegmentMatcher::class)
        );

        $this->expectException(NoSuchEntityException::class);
        $membership->getCustomerIds(99);
    }

    public function testACustomersSegmentsAreTheEnabledOnesTheyMatch(): void
    {
        $collection = $this->createMock(Collection::class);
        $collection->expects(self::once())->method('addFieldToFilter')->with('enabled', '1');
        $collection->method('getIterator')->willReturn(new \ArrayIterator([
            $this->segmentRow(4),
            new DataObject(['entity_id' => 6]),
            $this->segmentRow(7),
            $this->segmentRow(8),
        ]));
        $collectionFactory = $this->createStub(CollectionFactory::class);
        $collectionFactory->method('create')->willReturn($collection);

        $matcher = $this->createMock(SegmentMatcher::class);
        $matcher->expects(self::exactly(3))->method('isCustomerInSegment')
            ->willReturnCallback(fn (int $segmentId, int $customerId) => $customerId === 21 && $segmentId !== 7);

        $membership = new SegmentMembership(
            $this->createStub(SegmentRepositoryInterface::class),
            $this->createStub(SegmentMemberStore::class),
            $this->createStub(SegmentAudienceSizePublisher::class),
            $collectionFactory,
            $matcher
        );

        self::assertSame([4, 8], $membership->getSegmentIds(21));
    }

    private function membership(
        SegmentInterface $segment,
        SegmentMemberStore $store,
        SegmentAudienceSizePublisher $publisher
    ): SegmentMembership {
        $repository = $this->createMock(SegmentRepositoryInterface::class);
        $repository->expects(self::once())->method('getById')->with(5)->willReturn($segment);

        return new SegmentMembership(
            $repository,
            $store,
            $publisher,
            $this->createStub(CollectionFactory::class),
            $this->createStub(SegmentMatcher::class)
        );
    }

    private function segment(bool $enabled): SegmentInterface
    {
        $segment = $this->createStub(SegmentInterface::class);
        $segment->method('isEnabled')->willReturn($enabled);

        return $segment;
    }

    private function segmentRow(int $id): Segment
    {
        $segment = (new \ReflectionClass(Segment::class))->newInstanceWithoutConstructor();
        $segment->setData('entity_id', $id);

        return $segment;
    }
}
