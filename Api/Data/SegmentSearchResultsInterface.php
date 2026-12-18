<?php
declare(strict_types=1);

namespace Ordo\Automation\Api\Data;

use Magento\Framework\Api\SearchResultsInterface;

interface SegmentSearchResultsInterface extends SearchResultsInterface
{
    /**
     * @return \Ordo\Automation\Api\Data\SegmentInterface[]
     */
    public function getItems();

    /**
     * @param \Ordo\Automation\Api\Data\SegmentInterface[] $items
     * @return $this
     */
    public function setItems(array $items);
}
