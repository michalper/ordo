<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Queue;

use Magento\Customer\Model\CustomerRegistry;
use Magento\Framework\Model\ResourceModel\Db\VersionControl\Snapshot;
use Magento\Newsletter\Model\CustomerSubscriberCache;

/**
 * Frees what Magento keeps for every customer it loaded: the model itself, the copy of its data
 * used to detect changes, and its newsletter subscription. Core keeps all three until the process
 * ends (~29 KB per customer), which suits a web request but not a queue consumer that serves tens
 * of thousands of customers.
 */
class LoadedCustomerReleaser
{
    /**
     * @param Snapshot $customerSnapshot the customer resource model's own instance (see di.xml)
     */
    public function __construct(
        private readonly CustomerRegistry $customerRegistry,
        private readonly CustomerSubscriberCache $customerSubscriberCache,
        private readonly Snapshot $customerSnapshot
    ) {
    }

    public function release(int $customerId): void
    {
        $this->customerRegistry->remove($customerId);
        $this->customerSubscriberCache->setCustomerSubscriber($customerId, null);
        // Drops every snapshot, not only this customer's: core has no per-id way. A customer
        // without one is simply saved in full.
        $this->customerSnapshot->clear();
    }
}
