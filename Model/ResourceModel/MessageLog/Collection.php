<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\ResourceModel\MessageLog;

use Magento\Framework\Model\ResourceModel\Db\Collection\AbstractCollection;
use Ordo\Automation\Model\MessageLog as MessageLogModel;
use Ordo\Automation\Model\ResourceModel\MessageLog as MessageLogResource;

class Collection extends AbstractCollection
{
    protected function _construct(): void
    {
        $this->_init(MessageLogModel::class, MessageLogResource::class);
    }

    public function addCustomerFilter(int $customerId): self
    {
        $this->addFieldToFilter('customer_id', ['eq' => $customerId]);

        return $this;
    }

    public function addToAddressFilter(string $address): self
    {
        $this->addFieldToFilter('to_address', ['eq' => $address]);

        return $this;
    }

    public function addSentSinceFilter(string $sentSince): self
    {
        $this->addFieldToFilter('sent_at', ['gteq' => $sentSince]);

        return $this;
    }

    /**
     * Excludes rows that never actually reached (or were never sent toward) the customer -
     * Model\Campaign\FrequencyCapManager uses this so an opted-out or already-suppressed "send"
     * doesn't itself count against the very cap that suppressed it. A failed or undelivered message
     * doesn't count either: with a wrong phone number a customer would otherwise use up their
     * allowance without getting anything, and lose the emails that do arrive.
     */
    public function addRealSendAttemptFilter(): self
    {
        $this->addFieldToFilter(
            'status',
            ['nin' => [
                MessageLogModel::STATUS_OPTED_OUT,
                MessageLogModel::STATUS_SUPPRESSED,
                MessageLogModel::STATUS_FAILED,
                MessageLogModel::STATUS_UNDELIVERED,
            ]]
        );

        return $this;
    }
}
