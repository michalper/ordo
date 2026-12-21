<?php
declare(strict_types=1);

namespace Ordo\Automation\Observer;

use Magento\Framework\Event\Observer as EventObserver;

/**
 * Listens for the "ordo_customer_tag_added" event CustomerTagManager fires (see its class doc
 * for why this is an event instead of a direct call), and dispatches "tag_added" campaigns.
 *
 * Publishes only when a campaign listens for "tag_added": the tagging crons' first run on a large
 * store adds tens of thousands of tags in one go (41,808 on the 50k-customer test store), which
 * would otherwise queue as many dispatch messages that do nothing.
 */
class DispatchTagAddedCampaigns extends AbstractDispatchListenedCampaignsOnEvent
{
    protected function triggerEventCode(): string
    {
        return 'tag_added';
    }

    protected function resolveContext(EventObserver $observer): ?array
    {
        $customerId = (int) $observer->getEvent()->getData('customer_id');
        $tag = (string) $observer->getEvent()->getData('tag');
        if ($customerId <= 0 || $tag === '') {
            return null;
        }

        return ['customer_id' => $customerId, 'tag' => $tag];
    }
}
