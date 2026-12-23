<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Track;

use Magento\Framework\Event\ManagerInterface as EventManagerInterface;
use Ordo\Automation\Model\VisitorEventLogger;

/**
 * Takes one on-site behavior event from a storefront, whichever way it came: the tracking endpoint
 * (Controller\Track\Event) or GraphQL (trackOrdoEvent). Both had a list of event types of their own,
 * so a headless storefront could not send the newer ones and campaigns based on them never started.
 */
class VisitorEventRecorder
{
    private const array ALLOWED_EVENT_TYPES = [
        'page_view',
        'product_view',
        'category_view',
        'element_clicked',
        'checkout_start',
        'exit_intent',
        'search_no_results',
        // utm_source/utm_campaign (docs/adr/0085) are automatic, like page_view - tracker.js
        // sends these itself when present in the landing URL's own query string, no theme
        // integration needed. VisitorAggregator tags on the first occurrence (not a repeated-
        // threshold signal like product_view/element_clicked), since a single ad click is the
        // whole signal.
        'utm_source',
        'utm_campaign',
    ];
    private const int MAX_KEY_LENGTH = 255;

    public function __construct(
        private readonly VisitorEventLogger $visitorEventLogger,
        private readonly EventManagerInterface $eventManager
    ) {
    }

    /**
     * @return bool false when the visitor id is missing or the event type is unknown
     */
    public function record(string $visitorId, string $eventType, ?string $eventKey, ?int $customerId): bool
    {
        if ($visitorId === '' || !in_array($eventType, self::ALLOWED_EVENT_TYPES, true)) {
            return false;
        }

        $eventKey = $eventKey !== null ? substr($eventKey, 0, self::MAX_KEY_LENGTH) : null;
        $this->visitorEventLogger->log($visitorId, $eventType, $eventKey, $customerId);

        // exit_intent is a live, anonymous-capable trigger (see
        // Api\Data\CampaignTriggerInterface::TRIGGER_EXIT_INTENT and docs/adr/0037), unlike every
        // other type above, which only ever feeds VisitorAggregator's threshold-based tagging -
        // dispatching it is this class's own job precisely because there's no Magento-core
        // event for "a visitor event came in" to observe instead.
        if ($eventType === 'exit_intent') {
            $this->eventManager->dispatch('ordo_visitor_exit_intent', ['visitor_id' => $visitorId]);
        }

        // search_no_results (docs/adr/0076) is also a live trigger, same reasoning as exit_intent
        // above - but unlike that one, a search is meaningful for a logged-in customer too, so
        // customer_id rides along whenever this request is authenticated.
        if ($eventType === 'search_no_results') {
            $this->eventManager->dispatch('ordo_visitor_search_no_results', [
                'visitor_id' => $visitorId,
                'customer_id' => $customerId,
            ]);
        }

        return true;
    }
}
