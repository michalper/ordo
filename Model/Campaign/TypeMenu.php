<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Campaign;

use Ordo\Automation\Model\Config\Source\TriggerEvent;
use Ordo\Automation\Model\Segment\ConditionMenu;

/**
 * The menus of the campaign Flow editor: triggers, conditions and actions in groups. The conditions have
 * the same names as on the segment form.
 */
class TypeMenu
{
    public function __construct(
        private readonly TriggerEvent $triggerEvent,
        private readonly ConditionPool $conditionPool,
        private readonly ActionPool $actionPool,
        private readonly TypeLabels $typeLabels,
        private readonly ConditionMenu $conditionMenu,
        private readonly MenuGroups $menuGroups
    ) {
    }

    /**
     * @return array<int, array{label: string, items: array<int, array{value: string, label: string}>}>
     */
    public function getTriggers(): array
    {
        return $this->group([
            (string) __('Orders') => [
                'order_placed', 'order_shipped', 'order_canceled', 'order_refunded', 'review_request_due',
            ],
            (string) __('Left without buying') => [
                'cart_abandoned', 'checkout_abandoned', 'browse_abandoned', 'wishlist_abandoned',
            ],
            (string) __('About the customer') => [
                'customer_registered', 'customer_anniversary', 'customer_inactive', 'tag_added',
                'segment_joined', 'segment_left', 'score_threshold_crossed', 'referral_signed_up', 'referral_converted',
            ],
            (string) __('Products') => ['price_drop', 'back_in_stock', 'search_no_results'],
            (string) __('Expiring soon') => ['loyalty_points_expiring', 'coupon_expiring'],
            (string) __('At a chosen time') => ['scheduled_at', 'recurring_schedule', 'segment_blast'],
            (string) __('Visitors without an account') => ['visitor_tag_added', 'exit_intent'],
            (string) __('Other systems') => ['webhook_received'],
        ], $this->getTriggerLabels());
    }

    /**
     * @return array<string, string> trigger event => name without the note in brackets
     */
    public function getTriggerLabels(): array
    {
        $labels = [];
        foreach ($this->triggerEvent->toOptionArray() as $option) {
            // "Exit Intent (anonymous)": the name of the group says what the brackets do.
            $labels[$option['value']] = (string) preg_replace('/\s*[(（].*$/u', '', (string) $option['label']);
        }

        return $labels;
    }

    /**
     * 'group' has no class in ConditionPool: Model\Condition\GroupWalker evaluates it before any lookup.
     *
     * @return array<int, array{label: string, items: array<int, array{value: string, label: string}>}>
     */
    public function getConditions(): array
    {
        return $this->conditionMenu->getCampaignGroups([...$this->conditionPool->getAvailableTypes(), 'group']);
    }

    /**
     * 'split' has no class in ActionPool: CampaignDispatcher::runSplit() handles it before any lookup.
     *
     * @return array<int, array{label: string, items: array<int, array{value: string, label: string}>}>
     */
    public function getActions(): array
    {
        $labels = [];
        foreach ([...$this->actionPool->getAvailableTypes(), 'split'] as $type) {
            $labels[$type] = $this->typeLabels->actionLabel($type);
        }

        return $this->group([
            (string) __('Send a message') => ['send_email', 'send_sms', 'send_rcs', 'send_whatsapp', 'send_push'],
            (string) __('Show in the shop') => ['popup', 'notify', 'nps_survey', 'generic_survey'],
            (string) __('Prepare for the message') => [
                'generate_coupon', 'add_product_recommendations', 'add_dynamic_content', 'generate_ai_content',
            ],
            (string) __('Update the customer') => [
                'add_tag', 'remove_tag', 'add_points', 'add_loyalty_points', 'assign_lead_routing_rule',
                'change_customer_group',
            ],
            (string) __('Testing') => ['split'],
            (string) __('Other systems') => ['send_webhook', 'send_ga4_event', 'send_meta_conversion_event'],
        ], $labels);
    }

    /**
     * @param array<string, string[]> $groups
     * @param array<string, string> $labels
     * @return array<int, array{label: string, items: array<int, array{value: string, label: string}>}>
     */
    private function group(array $groups, array $labels): array
    {
        return $this->menuGroups->arrange(array_map(
            static fn (array $types): array => array_replace(
                array_fill_keys($types, ''),
                array_intersect_key($labels, array_flip($types))
            ),
            $groups
        ), $labels);
    }
}
