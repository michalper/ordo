<?php
declare(strict_types=1);

namespace Ordo\Automation\Observer;

use Magento\Framework\DataObject;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Ordo\Automation\Model\SalesRule\Condition\CustomerSegment;

/**
 * Adds "Customer is in Ordo segment" to a cart price rule's condition picker, through the event
 * Magento's own cart rule conditions list dispatches for extra conditions
 * (salesrule_rule_condition_combine).
 */
class AddSegmentSalesRuleCondition implements ObserverInterface
{
    public function execute(Observer $observer): void
    {
        $additional = $observer->getEvent()->getData('additional');
        if (!$additional instanceof DataObject) {
            return;
        }

        $conditions = $additional->getData('conditions');
        $conditions = is_array($conditions) ? $conditions : [];
        $conditions[] = [
            'label' => __('Ordo Automation'),
            'value' => [
                [
                    'value' => CustomerSegment::class . '|' . CustomerSegment::ATTRIBUTE,
                    'label' => __('Customer is in Ordo segment'),
                ],
            ],
        ];
        $additional->setData('conditions', $conditions);
    }
}
