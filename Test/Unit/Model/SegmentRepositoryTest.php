<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model;

use Magento\Framework\Api\SearchCriteria\CollectionProcessorInterface;
use Magento\Framework\Api\SearchCriteriaInterface;
use Magento\Framework\DataObject;
use Magento\Framework\Exception\NoSuchEntityException;
use Ordo\Automation\Api\Data\SegmentSearchResultsInterface;
use Ordo\Automation\Api\Data\SegmentSearchResultsInterfaceFactory;
use Ordo\Automation\Model\ResourceModel\Segment as SegmentResource;
use Ordo\Automation\Model\ResourceModel\Segment\Collection;
use Ordo\Automation\Model\ResourceModel\Segment\CollectionFactory;
use Ordo\Automation\Model\Segment;
use Ordo\Automation\Model\SegmentFactory;
use Ordo\Automation\Model\SegmentRepository;
use PHPUnit\Framework\TestCase;

class SegmentRepositoryTest extends TestCase
{
    private SegmentResource $resource;
    private SegmentFactory $segmentFactory;
    private CollectionFactory $collectionFactory;
    private SegmentSearchResultsInterfaceFactory $searchResultsFactory;
    private CollectionProcessorInterface $collectionProcessor;
    private SegmentRepository $repository;

    protected function setUp(): void
    {
        $this->resource = $this->createStub(SegmentResource::class);
        $this->segmentFactory = $this->createStub(SegmentFactory::class);
        $this->collectionFactory = $this->createStub(CollectionFactory::class);
        $this->searchResultsFactory = $this->createStub(SegmentSearchResultsInterfaceFactory::class);
        $this->collectionProcessor = $this->createStub(CollectionProcessorInterface::class);

        $this->repository = new SegmentRepository(
            $this->resource,
            $this->segmentFactory,
            $this->collectionFactory,
            $this->searchResultsFactory,
            $this->collectionProcessor
        );
    }

    public function testGetByIdReturnsLoadedSegment(): void
    {
        $segment = $this->createStub(Segment::class);
        $segment->method('getEntityId')->willReturn(5);
        $this->segmentFactory->method('create')->willReturn($segment);

        self::assertSame($segment, $this->repository->getById(5));
    }

    public function testGetByIdThrowsWhenNotFound(): void
    {
        $segment = $this->createStub(Segment::class);
        $segment->method('getEntityId')->willReturn(null);
        $this->segmentFactory->method('create')->willReturn($segment);

        $this->expectException(NoSuchEntityException::class);
        $this->repository->getById(99);
    }

    public function testGetListBuildsSearchResults(): void
    {
        $criteria = $this->createStub(SearchCriteriaInterface::class);
        $collection = $this->createStub(Collection::class);
        $segment = $this->createStub(Segment::class);
        $collection->method('getItems')->willReturn([4 => $segment, 5 => new DataObject()]);
        $collection->method('getSize')->willReturn(2);
        $this->collectionFactory->method('create')->willReturn($collection);

        $searchResults = $this->createMock(SegmentSearchResultsInterface::class);
        $searchResults->expects(self::once())->method('setSearchCriteria')->with($criteria);
        $searchResults->expects(self::once())->method('setItems')->with([4 => $segment]);
        $searchResults->expects(self::once())->method('setTotalCount')->with(2);
        $this->searchResultsFactory->method('create')->willReturn($searchResults);

        self::assertSame($searchResults, $this->repository->getList($criteria));
    }
}
