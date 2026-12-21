<?php
declare(strict_types=1);

namespace Ordo\Automation\Observer;

use Magento\Framework\Event\Observer as EventObserver;
use Magento\Framework\Event\ObserverInterface;
use Ordo\Automation\Model\CampaignDispatcher;
use Ordo\Automation\Model\Queue\CampaignDispatchPublisher;

/**
 * The bulk counterpart of DispatchTagAddedCampaigns: one "ordo_customer_tags_added" event for a
 * chunk of customers who just got the same tag (CustomerTagManager's bulk adds) becomes
 * tag_added queue messages carrying up to CampaignDispatchPublisher::BATCH_SIZE customers each,
 * instead of one message per customer. Nothing is published while no campaign listens.
 */
class DispatchBulkTagAddedCampaigns implements ObserverInterface
{
    public function __construct(
        private readonly CampaignDispatchPublisher $campaignDispatchPublisher,
        private readonly CampaignDispatcher $campaignDispatcher
    ) {
    }

    public function execute(EventObserver $observer): void
    {
        $rawTag = $observer->getEvent()->getData('tag');
        $tag = is_string($rawTag) ? $rawTag : '';
        $customerIds = (array) $observer->getEvent()->getData('customer_ids');
        if ($tag === '' || $customerIds === []
            || !$this->campaignDispatcher->hasCampaignsForTrigger('tag_added')
        ) {
            return;
        }

        $contexts = [];
        foreach ($customerIds as $rawCustomerId) {
            $customerId = is_numeric($rawCustomerId) ? (int) $rawCustomerId : 0;
            if ($customerId > 0) {
                $contexts[] = ['customer_id' => $customerId, 'tag' => $tag];
            }
        }

        $this->campaignDispatchPublisher->publishMany('tag_added', $contexts);
    }
}
