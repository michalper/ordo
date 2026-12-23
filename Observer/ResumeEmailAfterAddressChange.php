<?php
declare(strict_types=1);

namespace Ordo\Automation\Observer;

use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Framework\Event\Observer as EventObserver;
use Magento\Framework\Event\ObserverInterface;
use Ordo\Automation\Model\ConsentManager;
use Psr\Log\LoggerInterface;

/**
 * Emails stopped because the address does not exist (ConsentManager::stopBouncedEmail()) start
 * again once the customer has another address. Never lets an error break the customer save.
 */
class ResumeEmailAfterAddressChange implements ObserverInterface
{
    public function __construct(
        private readonly ConsentManager $consentManager,
        private readonly LoggerInterface $logger
    ) {
    }

    public function execute(EventObserver $observer): void
    {
        $customer = $observer->getEvent()->getData('customer_data_object');
        $before = $observer->getEvent()->getData('orig_customer_data_object');
        if (!$customer instanceof CustomerInterface || !$before instanceof CustomerInterface) {
            return;
        }

        if (strcasecmp((string) $customer->getEmail(), (string) $before->getEmail()) === 0) {
            return;
        }

        $customerId = (int) $customer->getId();
        try {
            $this->consentManager->resumeBouncedEmail($customerId);
        } catch (\Throwable $e) {
            $this->logger->error(sprintf(
                'Ordo_Automation: could not resume emails of customer #%d after an address change: %s',
                $customerId,
                $e->getMessage()
            ));
        }
    }
}
