<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Segment;

/**
 * One readable sentence per condition type for the segment form ("Lives in %1"), where %1, %2...
 * are the type's own fields in ConditionInterface::getParamFields() order. A whole sentence, not a
 * label glued to a value, so a translation can put the field wherever its grammar needs it.
 *
 * A type without a sentence here (a condition a store registered itself) still works: the form
 * falls back to its label followed by its fields.
 */
class ConditionSentences
{
    public function get(string $type): string
    {
        return $this->all()[$type] ?? '';
    }

    /**
     * @return array<string, string>
     */
    private function all(): array
    {
        return [
            'tag' => (string) __('Has the tag %1'),
            'visitor_tag' => (string) __('The visitor has the tag %1'),
            'order_total_gte' => (string) __('The order total is at least %1'),
            'order_placed_by' => (string) __('The order was placed %1'),
            'cart_subtotal_gte' => (string) __('The cart subtotal is at least %1'),
            'refund_total_gte' => (string) __('The refunded amount is at least %1'),
            'score_at_least' => (string) __('Has a score of at least %1'),
            'recency_days_at_most' => (string) __('Last ordered at most %1 days ago'),
            'order_frequency_at_least' => (string) __('Number of orders is at least %1'),
            'monetary_total_at_least' => (string) __('Spent at least %1 in total'),
            'recency_percentile_at_least' => (string) __('Ordered more recently than %1% of customers'),
            'order_frequency_percentile_at_least' => (string) __('Orders more often than %1% of customers'),
            'monetary_percentile_at_least' => (string) __('Spends more than %1% of customers'),
            'in_segment' => (string) __('Is in the segment %1'),
            'not_in_segment' => (string) __('Is not in the segment %1'),
            'on_segment_list' => (string) __('Is on the last counted list of the segment %1'),
            'loyalty_tier_at_least' => (string) __('Has the loyalty tier %1 or higher'),
            'nps_score_at_least' => (string) __('Gave at least %1 in the NPS survey'),
            'nps_score_at_most' => (string) __('Gave at most %1 in the NPS survey'),
            'clv_at_least' => (string) __('Projected lifetime value is at least %1'),
            'purchased_sku' => (string) __('Bought the product %1'),
            'purchased_category' => (string) __('Bought something from the category %1'),
            'event_occurred' => (string) __('%1 in the last %3 days, product: %2'),
            'message_engaged' => (string) __('Message from the campaign %1: %2 in the last %3 days'),
            'reorder_cycle_at_risk' => (string) __('Is late with a reorder: at least %1 times the usual cycle'),
            'churn_risk_at_least' => (string) __('Has not ordered for at least %1 times their usual gap'),
            'country_in' => (string) __('Lives in %1'),
            'customer_group_is' => (string) __('Belongs to the customer group %1'),
            'survey_response_equals' => (string) __('Answered the question %1 with %2'),
        ];
    }
}
