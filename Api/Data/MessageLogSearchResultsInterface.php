<?php
declare(strict_types=1);

namespace Ordo\Automation\Api\Data;

use Magento\Framework\Api\SearchResultsInterface;

interface MessageLogSearchResultsInterface extends SearchResultsInterface
{
    /**
     * @return \Ordo\Automation\Api\Data\MessageLogInterface[]
     */
    public function getItems();

    /**
     * @param \Ordo\Automation\Api\Data\MessageLogInterface[] $items
     * @return $this
     */
    public function setItems(array $items);
}
