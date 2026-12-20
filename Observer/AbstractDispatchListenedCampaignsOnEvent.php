<?php
declare(strict_types=1);

namespace Ordo\Automation\Observer;

use Magento\Framework\Event\Observer as EventObserver;
use Ordo\Automation\Model\CampaignDispatcher;
use Ordo\Automation\Model\Queue\CampaignDispatchPublisher;

/**
 * For the storefront's live, high-volume triggers (exit_intent, search_no_results), which fire
 * from anonymous page traffic whether or not any campaign uses them: publishes only when at least
 * one enabled campaign listens for the trigger, using CampaignDispatcher's own cached
 * trigger-to-campaigns lookup (cleared on campaign/trigger save). Otherwise every exit or empty
 * search on the store would queue a campaign dispatch message that does nothing.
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
