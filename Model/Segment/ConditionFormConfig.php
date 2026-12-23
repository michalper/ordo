<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Segment;

use Magento\Directory\Model\Config\Source\Country;
use Ordo\Automation\Model\Campaign\ConditionPool;
use Ordo\Automation\Model\Campaign\TypeLabels;
use Ordo\Automation\Model\Condition\GroupRowNormalizer;
use Ordo\Automation\Model\Config\Source\Category;

/**
 * Everything view/adminhtml/web/js/segment-condition-builder.js needs to draw the segment form's
 * conditions: the condition types with their sentence and fields, and the translated texts.
 *
 * The fields come from ConditionInterface::getParamFields(), the same list the save side and the
 * campaign Flow editor use, so a new condition type shows up in the segment form by itself.
 */
class ConditionFormConfig
{
    /** Never match in a segment: they look at the order or visit that started a campaign. */
    private const array CAMPAIGN_ONLY_TYPES = [
        'order_total_gte',
        'cart_subtotal_gte',
        'refund_total_gte',
        'visitor_tag',
    ];

    private const array NUMBER_FIELDS = [
        'amount',
        'threshold',
        'days',
        'count',
        'percentile',
        'ratio_at_least',
        'churn_risk_ratio_at_least',
        'within_days',
        'engagement_within_days',
    ];

    private const array SKU_FIELDS = ['sku', 'event_key'];

    /** Empty means "any product", so it is not reported as missing. */
    private const array OPTIONAL_FIELDS = ['event_key'];

    public function __construct(
        private readonly ConditionPool $conditionPool,
        private readonly TypeLabels $typeLabels,
        private readonly ConditionSentences $conditionSentences,
        private readonly Country $countrySource,
        private readonly Category $categorySource
    ) {
    }

    /**
     * @return array{types: array<int, array<string, mixed>>, categories: string[], maxConditions: int,
     *     texts: array<string, string>}
     */
    public function get(): array
    {
        $types = [];
        foreach ($this->conditionPool->getAvailableTypes() as $type) {
            $types[] = [
                'type' => $type,
                'label' => $this->typeLabels->conditionLabel($type),
                'category' => $this->typeLabels->conditionCategory($type),
                'sentence' => $this->conditionSentences->get($type),
                'campaignOnly' => in_array($type, self::CAMPAIGN_ONLY_TYPES, true),
                'fields' => array_map(
                    $this->field(...),
                    array_values($this->conditionPool->get($type)?->getParamFields() ?? [])
                ),
            ];
        }

        return [
            'types' => $types,
            'categories' => $this->typeLabels->conditionCategoryOrder(),
            'maxConditions' => GroupRowNormalizer::MAX_CONDITIONS_PER_LIST,
            'texts' => $this->texts(),
        ];
    }

    /**
     * @param array{name: string, label?: string, notice?: string, options?: array<int|string, string>,
     *     type?: string} $field
     * @return array<string, mixed>
     */
    private function field(array $field): array
    {
        $name = $field['name'];
        $config = [
            'name' => $name,
            'label' => $field['label'] ?? $name,
            'optional' => in_array($name, self::OPTIONAL_FIELDS, true),
        ];

        if (($field['type'] ?? '') === 'tag_multiselect') {
            return $config + ['kind' => 'tags'];
        }
        if ($name === 'countries') {
            return $config + ['kind' => 'list', 'options' => $this->options($this->countrySource->toOptionArray(true))];
        }
        if ($name === 'category_id') {
            return $config + ['kind' => 'select', 'options' => $this->options($this->categorySource->toOptionArray())];
        }
        if (isset($field['options'])) {
            return $config + ['kind' => 'select', 'options' => $this->optionsFromMap($field['options'])];
        }
        if (in_array($name, self::SKU_FIELDS, true)) {
            return $config + ['kind' => 'sku'];
        }

        return $config + ['kind' => in_array($name, self::NUMBER_FIELDS, true) ? 'number' : 'text'];
    }

    /**
     * A list, not a map: a JavaScript object sorts numeric keys, which would lose the order.
     *
     * @param array<int|string, string> $map
     * @return array<int, array{value: string, label: string}>
     */
    private function optionsFromMap(array $map): array
    {
        $options = [];
        foreach ($map as $value => $label) {
            $options[] = ['value' => (string) $value, 'label' => $label];
        }

        return $options;
    }

    /**
     * @param array<mixed> $source
     * @return array<int, array{value: string, label: string}>
     */
    private function options(array $source): array
    {
        $options = [];
        foreach ($source as $option) {
            if (!is_array($option) || !is_scalar($option['value'] ?? null)) {
                continue;
            }
            $label = $option['label'] ?? '';
            $options[] = [
                'value' => (string) $option['value'],
                'label' => is_scalar($label) || $label instanceof \Stringable ? (string) $label : '',
            ];
        }

        return $options;
    }

    /**
     * @return array<string, string>
     */
    private function texts(): array
    {
        return [
            'and' => (string) __('and'),
            'or' => (string) __('or'),
            'switchLogic' => (string) __('Click to switch between "and" and "or"'),
            'addCondition' => (string) __('Add Condition'),
            'addGroup' => (string) __('Add Group'),
            'addToGroup' => (string) __('Add a condition to this group'),
            'groupAll' => (string) __('Meets all of these conditions'),
            'groupAny' => (string) __('Meets at least one of these conditions'),
            'removeCondition' => (string) __('Remove condition'),
            'removeGroup' => (string) __('Remove group'),
            'remove' => (string) __('Remove'),
            'add' => (string) __('add'),
            'choose' => (string) __('Choose…'),
            'anyProduct' => (string) __('any product'),
            'missing' => (string) __('Fill in this condition, otherwise it matches nobody.'),
            'empty' => (string) __('There are no conditions yet. A segment without conditions matches nobody.'),
            'emptyGroup' => (string) __('This group is empty, so it matches nobody.'),
            'limit' => (string) __('One list can hold up to 10 conditions.'),
            'campaignOnly' => (string) __(
                'This checks the order, cart or visitor that started a campaign. A segment has none of these,'
                . ' so nobody ever matches. Remove it and pick another condition.'
            ),
            'search' => (string) __('Search conditions'),
            'nothingFound' => (string) __('No condition matches this search.'),
            'close' => (string) __('Close'),
            'undo' => (string) __('Undo'),
        ];
    }
}
