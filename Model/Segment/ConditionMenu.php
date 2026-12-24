<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Segment;

use Ordo\Automation\Model\Campaign\MenuGroups;
use Ordo\Automation\Model\Campaign\TypeLabels;

/**
 * The list "Add Condition" opens on the segment form: conditions grouped by what a merchant wants to
 * know about a customer, under short names. The campaign Flow editor offers them the same way.
 */
class ConditionMenu
{
    /** Never match in a segment: they look at what started a campaign or at the stored list of a segment. */
    private const array CAMPAIGN_ONLY_TYPES = [
        'order_total_gte',
        'order_placed_by',
        'cart_subtotal_gte',
        'refund_total_gte',
        'visitor_tag',
        'on_segment_list',
    ];

    public function __construct(
        private readonly TypeLabels $typeLabels,
        private readonly MenuGroups $menuGroups
    ) {
    }

    public function isCampaignOnly(string $type): bool
    {
        return in_array($type, self::CAMPAIGN_ONLY_TYPES, true);
    }

    /**
     * @param string[] $types the registered condition types
     * @return array<int, array{label: string, items: array<int, array{value: string, label: string}>}>
     */
    public function getGroups(array $types): array
    {
        return $this->menuGroups->arrange($this->groups(), $this->labels(array_filter(
            $types,
            fn (string $type): bool => !$this->isCampaignOnly($type)
        )));
    }

    /**
     * The same list for a campaign, with what only a campaign can check.
     *
     * @param string[] $types
     * @return array<int, array{label: string, items: array<int, array{value: string, label: string}>}>
     */
    public function getCampaignGroups(array $types): array
    {
        $groups = $this->groups();
        $aboutTheCustomer = (string) __('About the customer');
        // On the segment form these say "another segment".
        $groups[$aboutTheCustomer]['in_segment'] = (string) __('Is in a segment');
        $groups[$aboutTheCustomer]['not_in_segment'] = (string) __('Is not in a segment');
        $groups[$aboutTheCustomer]['on_segment_list'] = (string) __('Is in a counted segment');

        return $this->menuGroups->arrange([
            (string) __('What started the campaign') => [
                'order_total_gte' => (string) __('Order value'),
                'order_placed_by' => (string) __('Order of a guest or a customer'),
                'cart_subtotal_gte' => (string) __('Cart value'),
                'refund_total_gte' => (string) __('Refund value'),
                'visitor_tag' => (string) __('Tag of a visitor without an account'),
            ],
            ...$groups,
            (string) __('Several conditions') => ['group' => (string) __('Group of conditions')],
        ], $this->labels($types));
    }

    /**
     * @param string[] $types
     * @return array<string, string>
     */
    private function labels(array $types): array
    {
        $labels = [];
        foreach ($types as $type) {
            $labels[$type] = $this->typeLabels->conditionLabel($type);
        }

        return $labels;
    }

    /**
     * @return array<string, array<string, string>>
     */
    private function groups(): array
    {
        return [
            (string) __('About the customer') => [
                'customer_group_is' => (string) __('Customer group'),
                'country_in' => (string) __('Country'),
                'tag' => (string) __('Tag'),
                'in_segment' => (string) __('Is in another segment'),
                'not_in_segment' => (string) __('Is not in another segment'),
            ],
            (string) __('Purchases') => [
                'recency_days_at_most' => (string) __('Time since the last order'),
                'order_frequency_at_least' => (string) __('Number of orders'),
                'monetary_total_at_least' => (string) __('Total spent'),
                'purchased_sku' => (string) __('Bought a product'),
                'purchased_category' => (string) __('Bought from a category'),
            ],
            (string) __('Activity') => [
                'event_occurred' => (string) __('Activity in the shop'),
                'message_engaged' => (string) __('Reaction to a message'),
            ],
            (string) __('Compared with other customers') => [
                'recency_percentile_at_least' => (string) __('Ordered more recently than others'),
                'order_frequency_percentile_at_least' => (string) __('Orders more often than others'),
                'monetary_percentile_at_least' => (string) __('Spends more than others'),
            ],
            (string) __('At risk of leaving') => [
                'reorder_cycle_at_risk' => (string) __('Late with a reorder'),
                'churn_risk_at_least' => (string) __('Silent for longer than usual'),
            ],
            (string) __('Loyalty and opinions') => [
                'score_at_least' => (string) __('Score'),
                'loyalty_tier_at_least' => (string) __('Loyalty tier'),
                'clv_at_least' => (string) __('Projected lifetime value'),
                'nps_score_at_least' => (string) __('NPS rating at least'),
                'nps_score_at_most' => (string) __('NPS rating at most'),
                'survey_response_equals' => (string) __('Survey answer'),
            ],
        ];
    }
}
