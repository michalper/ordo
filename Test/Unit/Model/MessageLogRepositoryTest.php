<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model;

use Magento\Framework\Api\SearchCriteria\CollectionProcessorInterface;
use Magento\Framework\Api\SearchCriteriaInterface;
use Magento\Framework\DataObject;
use Ordo\Automation\Api\Data\MessageLogSearchResultsInterface;
use Ordo\Automation\Api\Data\MessageLogSearchResultsInterfaceFactory;
use Ordo\Automation\Model\MessageLog;
use Ordo\Automation\Model\MessageLogRepository;
use Ordo\Automation\Model\ResourceModel\MessageLog\Collection;
use Ordo\Automation\Model\ResourceModel\MessageLog\CollectionFactory;
use PHPUnit\Framework\TestCase;

class MessageLogRepositoryTest extends TestCase
{
    public function testGetListAppliesTheCriteriaAndBuildsSearchResults(): void
    {
        $criteria = $this->createStub(SearchCriteriaInterface::class);
        $row = $this->createStub(MessageLog::class);
        $collection = $this->createStub(Collection::class);
        $collection->method('getItems')->willReturn([3 => $row, 4 => new DataObject()]);
        $collection->method('getSize')->willReturn(9);
        $collectionFactory = $this->createStub(CollectionFactory::class);
        $collectionFactory->method('create')->willReturn($collection);

        $processor = $this->createMock(CollectionProcessorInterface::class);
        $processor->expects(self::once())->method('process')->with($criteria, $collection);

        $searchResults = $this->createMock(MessageLogSearchResultsInterface::class);
        $searchResults->expects(self::once())->method('setSearchCriteria')->with($criteria);
        $searchResults->expects(self::once())->method('setItems')->with([3 => $row]);
        $searchResults->expects(self::once())->method('setTotalCount')->with(9);
        $searchResultsFactory = $this->createStub(MessageLogSearchResultsInterfaceFactory::class);
        $searchResultsFactory->method('create')->willReturn($searchResults);

        $repository = new MessageLogRepository($collectionFactory, $searchResultsFactory, $processor);

        self::assertSame($searchResults, $repository->getList($criteria));
    }
}
