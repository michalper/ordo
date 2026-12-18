<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Observer;

use Magento\Framework\DataObject;
use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use Ordo\Automation\Model\SalesRule\Condition\CustomerSegment;
use Ordo\Automation\Observer\AddSegmentSalesRuleCondition;
use PHPUnit\Framework\TestCase;

class AddSegmentSalesRuleConditionTest extends TestCase
{
    public function testTheSegmentConditionIsAddedNextToOtherModulesConditions(): void
    {
        $other = ['label' => 'Other module', 'value' => [['value' => 'X', 'label' => 'x']]];
        $additional = new DataObject(['conditions' => [$other]]);

        (new AddSegmentSalesRuleCondition())->execute($this->observer($additional));

        $conditions = $additional->getData('conditions');
        self::assertCount(2, $conditions);
        self::assertSame($other, $conditions[0]);
        self::assertSame('Ordo Automation', (string) $conditions[1]['label']);
        self::assertSame(CustomerSegment::class . '|ordo_segment', $conditions[1]['value'][0]['value']);
        self::assertSame('Customer is in Ordo segment', (string) $conditions[1]['value'][0]['label']);
    }

    public function testItStartsTheListWhenNoOtherModuleAddedOne(): void
    {
        $additional = new DataObject();

        (new AddSegmentSalesRuleCondition())->execute($this->observer($additional));

        self::assertCount(1, $additional->getData('conditions'));
    }

    public function testAnEventWithoutTheListIsIgnored(): void
    {
        $this->expectNotToPerformAssertions();

        (new AddSegmentSalesRuleCondition())->execute($this->observer(null));
    }

    private function observer(?DataObject $additional): Observer
    {
        return new Observer(['event' => new Event(['additional' => $additional])]);
    }
}
