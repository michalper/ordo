<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\GraphQl\Resolver;

use Magento\Authorization\Model\UserContextInterface;
use Magento\Framework\GraphQl\Config\Element\Field;
use Magento\Framework\GraphQl\Schema\Type\ResolveInfo;
use Magento\GraphQl\Model\Query\ContextInterface;
use Ordo\Automation\Model\GraphQl\CustomerIdResolver;
use Ordo\Automation\Model\GraphQl\Resolver\MySegments;
use Ordo\Automation\Model\ResourceModel\Segment\Collection as SegmentCollection;
use Ordo\Automation\Model\ResourceModel\Segment\CollectionFactory as SegmentCollectionFactory;
use Ordo\Automation\Model\Segment;
use Ordo\Automation\Model\Segment\SegmentMatcher;
use PHPUnit\Framework\TestCase;

class MySegmentsTest extends TestCase
{
    private SegmentMatcher $segmentMatcher;

    protected function setUp(): void
    {
        $this->segmentMatcher = $this->createStub(SegmentMatcher::class);
    }

    /**
     * Each test builds its own factory/collection pair rather than sharing one from setUp() -
     * every test here needs different iterator contents, and re-stubbing the SAME mock's
     * method() a second time mid-test is a no-op in PHPUnit (the first-registered matcher wins),
     * not a replacement - a fresh pair per test avoids relying on that at all.
     */
    private function makeResolver(SegmentCollectionFactory $segmentCollectionFactory): MySegments
    {
        return new MySegments(new CustomerIdResolver(), $segmentCollectionFactory, $this->segmentMatcher);
    }

    private function makeFactory(SegmentCollection $collection): SegmentCollectionFactory
    {
        $factory = $this->createStub(SegmentCollectionFactory::class);
        $factory->method('create')->willReturn($collection);

        return $factory;
    }

    /**
     * @param Segment[] $segments
     */
    private function makeCollection(array $segments): SegmentCollection
    {
        $collection = $this->createStub(SegmentCollection::class);
        $collection->method('addFieldToFilter')->willReturnSelf();
        $collection->method('getIterator')->willReturn(new \ArrayIterator($segments));

        return $collection;
    }

    private function resolve(MySegments $resolver, int $userId): mixed
    {
        $context = $this->createStub(ContextInterface::class);
        $context->method('getUserId')->willReturn($userId);
        $context->method('getUserType')->willReturn(UserContextInterface::USER_TYPE_CUSTOMER);

        return $resolver->resolve(
            $this->createStub(Field::class),
            $context,
            $this->createStub(ResolveInfo::class),
            null,
            null
        );
    }

    private function stubSegment(int $id, string $name): Segment
    {
        $segment = $this->createStub(Segment::class);
        $segment->method('getEntityId')->willReturn($id);
        $segment->method('getName')->willReturn($name);

        return $segment;
    }

    public function testReturnsEmptyArrayForGuestWithoutEvenBuildingTheCollection(): void
    {
        $factory = $this->createMock(SegmentCollectionFactory::class);
        $factory->expects(self::never())->method('create');

        self::assertSame([], $this->resolve($this->makeResolver($factory), 0));
    }

    public function testFiltersToEnabledAndCustomerFacingSegmentsOnly(): void
    {
        $collection = $this->createMock(SegmentCollection::class);
        $collection->expects(self::exactly(2))
            ->method('addFieldToFilter')
            ->willReturnMap([
                ['enabled', '1', $collection],
                ['customer_facing', '1', $collection],
            ]);
        $collection->method('getIterator')->willReturn(new \ArrayIterator([]));

        $resolver = $this->makeResolver($this->makeFactory($collection));

        self::assertSame([], $this->resolve($resolver, 42));
    }

    public function testSkipsAnItemThatIsNotActuallySegmentInstanceInsteadOfErroring(): void
    {
        // The Collection's own iterator has no generic item-type annotation for PHPStan/static
        // analysis to enforce at the type level (see MySegments::resolve()'s own comment) - this
        // proves the real, runtime instanceof guard actually does something, not just satisfies
        // a type checker.
        $vip = $this->stubSegment(1, 'VIP customers');
        $collection = $this->createStub(SegmentCollection::class);
        $collection->method('addFieldToFilter')->willReturnSelf();
        $collection->method('getIterator')->willReturn(new \ArrayIterator([$vip, 'not a segment', null]));

        $resolver = $this->makeResolver($this->makeFactory($collection));

        $this->segmentMatcher->method('isCustomerInSegment')->willReturn(true);

        self::assertSame(
            [['entity_id' => 1, 'name' => 'VIP customers']],
            $this->resolve($resolver, 42)
        );
    }

    public function testReturnsOnlyTheSegmentsTheCustomerActuallyMatches(): void
    {
        $vip = $this->stubSegment(1, 'VIP customers');
        $internal = $this->stubSegment(2, 'Internal ops cohort');
        $collection = $this->makeCollection([$vip, $internal]);
        $resolver = $this->makeResolver($this->makeFactory($collection));

        $this->segmentMatcher->method('isCustomerInSegment')->willReturnMap([
            [1, 42, true],
            [2, 42, false],
        ]);

        self::assertSame(
            [['entity_id' => 1, 'name' => 'VIP customers']],
            $this->resolve($resolver, 42)
        );
    }
}
