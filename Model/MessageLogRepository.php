<?php
declare(strict_types=1);

namespace Ordo\Automation\Model;

use Magento\Framework\Api\SearchCriteria\CollectionProcessorInterface;
use Magento\Framework\Api\SearchCriteriaInterface;
use Ordo\Automation\Api\Data\MessageLogInterface;
use Ordo\Automation\Api\Data\MessageLogSearchResultsInterface;
use Ordo\Automation\Api\Data\MessageLogSearchResultsInterfaceFactory;
use Ordo\Automation\Api\MessageLogRepositoryInterface;
use Ordo\Automation\Model\ResourceModel\MessageLog\CollectionFactory as MessageLogCollectionFactory;

class MessageLogRepository implements MessageLogRepositoryInterface
{
    public function __construct(
        private readonly MessageLogCollectionFactory $messageLogCollectionFactory,
        private readonly MessageLogSearchResultsInterfaceFactory $searchResultsFactory,
        private readonly CollectionProcessorInterface $collectionProcessor
    ) {
    }

    public function getList(SearchCriteriaInterface $searchCriteria): MessageLogSearchResultsInterface
    {
        $collection = $this->messageLogCollectionFactory->create();
        $this->collectionProcessor->process($searchCriteria, $collection);

        $searchResults = $this->searchResultsFactory->create();
        $searchResults->setSearchCriteria($searchCriteria);
        $searchResults->setItems(array_filter(
            $collection->getItems(),
            static fn ($item) => $item instanceof MessageLogInterface
        ));
        $searchResults->setTotalCount($collection->getSize());

        return $searchResults;
    }
}
