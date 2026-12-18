<?php
declare(strict_types=1);

namespace Ordo\Automation\Model;

use Magento\Framework\Api\SearchCriteria\CollectionProcessorInterface;
use Magento\Framework\Api\SearchCriteriaInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Ordo\Automation\Api\Data\SegmentInterface;
use Ordo\Automation\Api\Data\SegmentSearchResultsInterface;
use Ordo\Automation\Api\Data\SegmentSearchResultsInterfaceFactory;
use Ordo\Automation\Api\SegmentRepositoryInterface;
use Ordo\Automation\Model\ResourceModel\Segment as SegmentResource;
use Ordo\Automation\Model\ResourceModel\Segment\CollectionFactory as SegmentCollectionFactory;

class SegmentRepository implements SegmentRepositoryInterface
{
    public function __construct(
        private readonly SegmentResource $segmentResource,
        private readonly SegmentFactory $segmentFactory,
        private readonly SegmentCollectionFactory $segmentCollectionFactory,
        private readonly SegmentSearchResultsInterfaceFactory $searchResultsFactory,
        private readonly CollectionProcessorInterface $collectionProcessor
    ) {
    }

    public function getById(int $segmentId): SegmentInterface
    {
        $segment = $this->segmentFactory->create();
        $this->segmentResource->load($segment, $segmentId);

        if (!$segment->getEntityId()) {
            throw new NoSuchEntityException(__('Segment with id "%1" does not exist.', $segmentId));
        }

        return $segment;
    }

    public function getList(SearchCriteriaInterface $searchCriteria): SegmentSearchResultsInterface
    {
        $collection = $this->segmentCollectionFactory->create();
        $this->collectionProcessor->process($searchCriteria, $collection);

        $searchResults = $this->searchResultsFactory->create();
        $searchResults->setSearchCriteria($searchCriteria);
        $searchResults->setItems(array_filter(
            $collection->getItems(),
            static fn ($item) => $item instanceof SegmentInterface
        ));
        $searchResults->setTotalCount($collection->getSize());

        return $searchResults;
    }
}
