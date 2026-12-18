<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Config\Source;

use Magento\Framework\Data\OptionSourceInterface;
use Ordo\Automation\Model\Campaign\ActionPool;
use Ordo\Automation\Model\Campaign\TypeLabels;

/**
 * See ConditionType — same idea, generated from ActionPool::getAvailableTypes(), plus the 'split'
 * pseudo-type (no ActionPool entry - see Block\Adminhtml\Campaign\Edit\Flow::getActionTypes()).
 * Without it the edit form's action Type select fell back to its first option for a saved split
 * row, so a plain "Save Campaign" replaced an A/B split with that action.
 */
class ActionType implements OptionSourceInterface
{
    public function __construct(
        private readonly ActionPool $actionPool,
        private readonly TypeLabels $typeLabels
    ) {
    }

    public function toOptionArray(): array
    {
        $options = [];
        foreach ([...$this->actionPool->getAvailableTypes(), 'split'] as $type) {
            $options[] = ['value' => $type, 'label' => $this->typeLabels->actionLabel($type)];
        }

        return $options;
    }
}
