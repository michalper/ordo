<?php
declare(strict_types=1);

namespace Ordo\Automation\Block\Adminhtml\Segment;

use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use Ordo\Automation\Model\Segment\ConditionFormConfig;

/**
 * Hands the condition types and texts to the segment form's condition editor
 * (view/adminhtml/web/js/segment-condition-builder.js).
 */
class ConditionBuilder extends Template
{
    /**
     * @param array<string, mixed> $data
     */
    public function __construct(
        Context $context,
        private readonly ConditionFormConfig $conditionFormConfig,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /**
     * Safe inside a script element: a name with "</script>" in it can't end the element early.
     */
    public function getConfigJson(): string
    {
        return json_encode(
            $this->conditionFormConfig->get(),
            JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE
        );
    }
}
