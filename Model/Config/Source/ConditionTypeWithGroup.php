<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Config\Source;

use Magento\Framework\Data\OptionSourceInterface;

/**
 * The condition Type dropdown on ordo_campaign_form.xml: everything ConditionType already lists
 * plus a synthetic "Group" option. Without it the select silently swapped a group saved in the Flow
 * editor for the first option on a plain "Save Campaign". The segment form doesn't use it: it has
 * its own condition editor (docs/adr/0154).
 *
 * 'group' is deliberately NOT registered in ConditionPool - the matcher/resolver/dispatcher code
 * all special-case `$spec['type'] === 'group'` BEFORE ever calling ConditionPool::get(), so
 * there's no real Condition class backing it, and ConditionPool::getAvailableTypes() (what
 * ConditionType itself lists) never needs to know it exists.
 */
class ConditionTypeWithGroup implements OptionSourceInterface
{
    public function __construct(
        private readonly ConditionType $conditionType
    ) {
    }

    /**
     * @return array<int, array{value: string, label: string|\Magento\Framework\Phrase}
     *     |array{value: array<int, array{value: string, label: string}>, label: string}>
     */
    public function toOptionArray(): array
    {
        $options = $this->conditionType->toOptionArray();
        $options[] = ['value' => 'group', 'label' => __('Group (nested AND/OR)')];

        return $options;
    }
}
