<?php
declare(strict_types=1);

namespace Ordo\Automation\Observer;

use Magento\Framework\Event\Observer as EventObserver;
use Ordo\Automation\Model\CampaignDispatcher;
use Ordo\Automation\Model\Queue\CampaignDispatchPublisher;

/**
 * For high-volume triggers that fire whether or not any campaign uses them - the storefront's
 * live ones (exit_intent, search_no_results) and tag_added, which the tagging crons fire in bulk:
 * publishes only when at least one enabled campaign listens for the trigger, using
 * CampaignDispatcher's own cached trigger-to-campaigns lookup (cleared on campaign/trigger save).
 * Otherwise every exit, empty search or bulk-added tag would queue a campaign dispatch message
 * that does nothing.
 */
abstract class AbstractDispatchListenedCampaignsOnEvent extends AbstractDispatchCampaignsOnEvent
{
    public function __construct(
        CampaignDispatchPublisher $campaignDispatchPublisher,
        private readonly CampaignDispatcher $campaignDispatcher
    ) {
        parent::__construct($campaignDispatchPublisher);
    }

    public function execute(EventObserver $observer): void
    {
        if (!$this->campaignDispatcher->hasCampaignsForTrigger($this->triggerEventCode())) {
            return;
        }

        parent::execute($observer);
    }
}
