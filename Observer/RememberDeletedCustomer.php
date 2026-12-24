<?php
declare(strict_types=1);

namespace Ordo\Automation\Observer;

use Magento\Customer\Model\Customer;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Event\Observer as EventObserver;
use Magento\Framework\Event\ObserverInterface;
use Ordo\Automation\Cron\CleanUpDeletedCustomers;

/**
 * Notes the id of a customer deleted in Magento, one insert, so that deleting many customers at
 * once stays fast. Cron\CleanUpDeletedCustomers deletes their Ordo data later. Runs inside
 * Magento's own transaction: a deletion that is rolled back leaves no note. See docs/adr/0166.
 */
class RememberDeletedCustomer implements ObserverInterface
{
    public function __construct(private readonly ResourceConnection $resourceConnection)
    {
    }

    public function execute(EventObserver $observer): void
    {
        $customer = $observer->getEvent()->getData('customer');
        $customerId = $customer instanceof Customer ? $customer->getId() : null;
        if (!is_numeric($customerId)) {
            return;
        }

        $this->resourceConnection->getConnection()->insertOnDuplicate(
            $this->resourceConnection->getTableName(CleanUpDeletedCustomers::TABLE),
            ['entity_id' => (int) $customerId],
            ['entity_id']
        );
    }
}
