<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\Segment;

use Magento\Framework\DataObject;
use Magento\Framework\Exception\NoSuchEntityException;
use Ordo\Automation\Api\Data\SegmentInterface;
use Ordo\Automation\Api\SegmentRepositoryInterface;
use Ordo\Automation\Model\ResourceModel\Segment\Collection;
use Ordo\Automation\Model\ResourceModel\Segment\CollectionFactory;
use Ordo\Automation\Model\Segment;
use Ordo\Automation\Model\Segment\SegmentMatcher;
use Ordo\Automation\Model\Segment\SegmentMemberResolver;
use Ordo\Automation\Model\Segment\SegmentMembership;
use PHPUnit\Framework\TestCase;

class SegmentMembershipTest extends TestCase
{
    public function testMembersOfAnEnabledSegmentAreListedAsIntegers(): void
    {
        $resolver = $this->createMock(SegmentMemberResolver::class);
        $resolver->expects(self::once())->method('getMatchingCustomerIds')->with(5)->willReturn([3 => '12', 9 => 40]);

        self::assertSame([12, 40], $this->membership($this->segment(true), $resolver)->getCustomerIds(5));
    }

    public function testADisabledSegmentHasNoMembers(): void
    {
        $resolver = $this->createMock(SegmentMemberResolver::class);
        $resolver->expects(self::never())->method('getMatchingCustomerIds');

        self::assertSame([], $this->membership($this->segment(false), $resolver)->getCustomerIds(5));
    }

    public function testAMissingSegmentIsNotFound(): void
    {
        $repository = $this->createStub(SegmentRepositoryInterface::class);
        $repository->method('getById')->willThrowException(new NoSuchEntityException(__('missing')));
        $membership = new SegmentMembership(
            $repository,
            $this->createStub(SegmentMemberResolver::class),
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
            $this->createStub(SegmentMemberResolver::class),
            $collectionFactory,
            $matcher
        );

        self::assertSame([4, 8], $membership->getSegmentIds(21));
    }

    private function membership(SegmentInterface $segment, SegmentMemberResolver $resolver): SegmentMembership
    {
        $repository = $this->createMock(SegmentRepositoryInterface::class);
        $repository->expects(self::once())->method('getById')->with(5)->willReturn($segment);

        return new SegmentMembership(
            $repository,
            $resolver,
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
