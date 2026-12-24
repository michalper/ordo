<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\Campaign;

use Ordo\Automation\Model\Campaign\ActionPool;
use Ordo\Automation\Model\Campaign\ConditionPool;
use Ordo\Automation\Model\Campaign\MenuGroups;
use Ordo\Automation\Model\Campaign\TypeLabels;
use Ordo\Automation\Model\Campaign\TypeMenu;
use Ordo\Automation\Model\Config\Source\TriggerEvent;
use Ordo\Automation\Model\Segment\ConditionMenu;
use PHPUnit\Framework\TestCase;

class TypeMenuTest extends TestCase
{
    /**
     * @param string[] $conditions
     * @param string[] $actions
     */
    private function makeMenu(array $conditions, array $actions): TypeMenu
    {
        $conditionPool = $this->createStub(ConditionPool::class);
        $conditionPool->method('getAvailableTypes')->willReturn($conditions);
        $actionPool = $this->createStub(ActionPool::class);
        $actionPool->method('getAvailableTypes')->willReturn($actions);
        $labels = new TypeLabels();

        return new TypeMenu(
            new TriggerEvent(),
            $conditionPool,
            $actionPool,
            $labels,
            new ConditionMenu($labels, new MenuGroups()),
            new MenuGroups()
        );
    }

    public function testActionsComeInTheOrderOfTheMenuAndUnknownOnesLast(): void
    {
        self::assertSame([
            ['label' => 'Send a message', 'items' => [
                ['value' => 'send_email', 'label' => 'Send Email'],
                ['value' => 'send_sms', 'label' => 'Send SMS'],
            ]],
            ['label' => 'Update the customer', 'items' => [['value' => 'add_tag', 'label' => 'Add a tag']]],
            ['label' => 'Testing', 'items' => [['value' => 'split', 'label' => 'A/B Split Test']]],
            ['label' => 'Other', 'items' => [['value' => 'my_action', 'label' => 'My Action']]],
        ], $this->makeMenu([], ['my_action', 'add_tag', 'send_sms', 'send_email'])->getActions());
    }

    public function testConditionsIncludeWhatOnlyACampaignCanCheckAndGroups(): void
    {
        self::assertSame([
            ['label' => 'What started the campaign', 'items' => [
                ['value' => 'order_total_gte', 'label' => 'Order value'],
                ['value' => 'order_placed_by', 'label' => 'Order of a guest or a customer'],
                ['value' => 'cart_subtotal_gte', 'label' => 'Cart value'],
                ['value' => 'refund_total_gte', 'label' => 'Refund value'],
                ['value' => 'visitor_tag', 'label' => 'Tag of a visitor without an account'],
            ]],
            ['label' => 'About the customer', 'items' => [
                ['value' => 'tag', 'label' => 'Tag'],
                ['value' => 'in_segment', 'label' => 'Is in a segment'],
                ['value' => 'not_in_segment', 'label' => 'Is not in a segment'],
                ['value' => 'on_segment_list', 'label' => 'Is in a counted segment'],
            ]],
            ['label' => 'Several conditions', 'items' => [['value' => 'group', 'label' => 'Group of conditions']]],
        ], $this->makeMenu(
            ['on_segment_list', 'not_in_segment', 'in_segment', 'tag', 'visitor_tag', 'refund_total_gte', 'cart_subtotal_gte', 'order_placed_by', 'order_total_gte'],
            []
        )->getConditions());
    }

    /**
     * A built-in type that nobody put in a group would end up under "Other".
     */
    public function testEveryBuiltInTypeHasItsGroup(): void
    {
        $menu = $this->makeMenu($this->registered('ConditionPool'), $this->registered('ActionPool'));
        $triggers = $menu->getTriggers();

        self::assertNotContains('Other', array_column($triggers, 'label'));
        self::assertNotContains('Other', array_column($menu->getConditions(), 'label'));
        self::assertNotContains('Other', array_column($menu->getActions(), 'label'));
        self::assertSame('Orders', $triggers[0]['label']);
        self::assertSame(['value' => 'order_placed', 'label' => 'Order Placed'], $triggers[0]['items'][0]);
        self::assertContains(
            ['value' => 'exit_intent', 'label' => 'Exit Intent'],
            array_merge(...array_column($triggers, 'items'))
        );
        self::assertCount(
            count((new TriggerEvent())->toOptionArray()),
            array_merge(...array_column($triggers, 'items'))
        );
    }

    /**
     * @return string[]
     */
    private function registered(string $pool): array
    {
        $di = simplexml_load_file(dirname(__DIR__, 4) . '/etc/di.xml');
        self::assertNotFalse($di);
        $types = array_map(
            strval(...),
            $di->xpath('//type[@name="Ordo\Automation\Model\Campaign\\' . $pool . '"]//item/@name') ?: []
        );
        self::assertNotSame([], $types);

        return $types;
    }
}
