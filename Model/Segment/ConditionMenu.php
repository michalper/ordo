<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Segment;

use Ordo\Automation\Model\Campaign\TypeLabels;

/**
 * The list "Add Condition" opens on the segment form: conditions grouped by what a merchant wants to
 * know about a customer, under short names. The campaign Flow editor has its own names (TypeLabels).
 */
class ConditionMenu
{
    /** Never match in a segment: they look at the order, cart or visitor that started a campaign. */
    private const array CAMPAIGN_ONLY_TYPES = [
        'order_total_gte',
        'cart_subtotal_gte',
        'refund_total_gte',
        'visitor_tag',
    ];

    public function __construct(
        private readonly TypeLabels $typeLabels
    ) {
    }

    public function isCampaignOnly(string $type): bool
    {
        return in_array($type, self::CAMPAIGN_ONLY_TYPES, true);
    }

    /**
     * @param string[] $types the registered condition types; one not listed below, e.g. from another
     *   module, comes last under its own label
     * @return array<int, array{label: string, items: array<int, array{type: string, label: string}>}>
     */
    public function getGroups(array $types): array
    {
        $left = array_fill_keys(array_filter(
            $types,
            fn (string $type): bool => !$this->isCampaignOnly($type)
        ), true);
        $groups = [];

        foreach ($this->groups() as $label => $names) {
            $names = array_intersect_key($names, $left);
            $left = array_diff_key($left, $names);
            $groups[] = ['label' => $label, 'items' => $this->items($names)];
        }

        $other = [];
        foreach (array_keys($left) as $type) {
            $other[$type] = $this->typeLabels->conditionLabel($type);
        }
        $groups[] = ['label' => (string) __('Other'), 'items' => $this->items($other)];

        return array_values(array_filter($groups, static fn (array $group): bool => $group['items'] !== []));
    }

    /**
     * @param array<string, string> $names
     * @return array<int, array{type: string, label: string}>
     */
    private function items(array $names): array
    {
        return array_map(
            static fn (string $type, string $label): array => ['type' => $type, 'label' => $label],
            array_keys($names),
            array_values($names)
        );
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
