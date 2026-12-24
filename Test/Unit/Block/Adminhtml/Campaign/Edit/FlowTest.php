<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Block\Adminhtml\Campaign\Edit;

use Magento\Backend\Block\Template\Context;
use Magento\Directory\Helper\Data as DirectoryHelper;
use Magento\Framework\Json\Helper\Data as JsonHelper;
use Magento\Framework\Registry;
use Ordo\Automation\Api\Campaign\ActionInterface;
use Ordo\Automation\Api\Campaign\ConditionInterface;
use Ordo\Automation\Block\Adminhtml\Campaign\Edit\Flow;
use Ordo\Automation\Model\Campaign;
use Ordo\Automation\Model\Campaign\ActionPool;
use Ordo\Automation\Model\Campaign\ConditionPool;
use Ordo\Automation\Model\Campaign\MenuGroups;
use Ordo\Automation\Model\Campaign\TypeLabels;
use Ordo\Automation\Model\Campaign\TypeMenu;
use Ordo\Automation\Model\CampaignAction;
use Ordo\Automation\Model\CampaignCondition;
use Ordo\Automation\Model\CampaignTrigger;
use Ordo\Automation\Model\Config\Source\SegmentOptions;
use Ordo\Automation\Model\Config\Source\TriggerEvent;
use Ordo\Automation\Model\ResourceModel\Campaign\Action\Collection as ActionCollection;
use Ordo\Automation\Model\ResourceModel\Campaign\Action\CollectionFactory as ActionCollectionFactory;
use Ordo\Automation\Model\ResourceModel\Campaign\Condition\Collection as ConditionCollection;
use Ordo\Automation\Model\ResourceModel\Campaign\Condition\CollectionFactory as ConditionCollectionFactory;
use Ordo\Automation\Model\ResourceModel\Campaign\Trigger\Collection as TriggerCollection;
use Ordo\Automation\Model\ResourceModel\Campaign\Trigger\CollectionFactory as TriggerCollectionFactory;
use Ordo\Automation\Model\Segment\ConditionMenu;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

/**
 * getFieldsConfig()'s own field content (labels/notices/options for a given condition/action
 * type) is no longer tested here - it's read straight from each ConditionPool/ActionPool-
 * registered class's own getParamFields(), tested in that class's own *Test.php. This file only
 * covers Flow's own composition: the trigger/condition/action chain building (getFlowDataJson()),
 * type/label lookups, and that getFieldsConfig() correctly passes each type through to its own
 * pool entry (or ActionPool::splitActionFields() for the one pseudo-type with no entry).
 */
class FlowTest extends TestCase
{
    private Registry $registry;
    private TriggerCollectionFactory $triggerCollectionFactory;
    private ConditionCollectionFactory $conditionCollectionFactory;
    private ActionCollectionFactory $actionCollectionFactory;
    private TriggerEvent $triggerEventSource;
    private ConditionPool $conditionPool;
    private ActionPool $actionPool;
    private SegmentOptions $segmentOptions;

    protected function setUp(): void
    {
        $this->registry = $this->createMock(Registry::class);
        $this->triggerCollectionFactory = $this->createStub(TriggerCollectionFactory::class);
        $this->conditionCollectionFactory = $this->createStub(ConditionCollectionFactory::class);
        $this->actionCollectionFactory = $this->createStub(ActionCollectionFactory::class);
        $this->triggerEventSource = $this->createStub(TriggerEvent::class);
        $this->triggerEventSource->method('toOptionArray')->willReturn([
            ['value' => 'order_placed', 'label' => __('Order Placed')],
        ]);
        $this->conditionPool = $this->createStub(ConditionPool::class);
        $this->conditionPool->method('getAvailableTypes')->willReturn(['order_total_gte', 'tag']);
        $this->actionPool = $this->createStub(ActionPool::class);
        $this->actionPool->method('getAvailableTypes')->willReturn(['add_tag', 'send_email']);
        $this->segmentOptions = $this->createStub(SegmentOptions::class);
        $this->segmentOptions->method('toOptionArray')->willReturn([
            ['value' => 3, 'label' => 'VIP customers'],
        ]);
    }

    private function makeBlock(?TypeLabels $typeLabels = null, bool $markEscapes = false): Flow
    {
        $escaper = $this->createStub(\Magento\Framework\Escaper::class);
        if ($markEscapes) {
            // Wraps escaped output in a visible marker, so a test can tell escaped text from raw.
            $escaper->method('escapeHtml')->willReturnCallback(static fn ($value): string => '{h:' . $value . '}');
            $escaper->method('escapeHtmlAttr')->willReturnCallback(static fn ($value): string => '{a:' . $value . '}');
        } else {
            $escaper->method('escapeHtml')->willReturnArgument(0);
            $escaper->method('escapeHtmlAttr')->willReturnArgument(0);
        }

        $context = $this->createStub(Context::class);
        $context->method('getEscaper')->willReturn($escaper);

        return new Flow(
            $context,
            $this->registry,
            $this->triggerCollectionFactory,
            $this->conditionCollectionFactory,
            $this->actionCollectionFactory,
            $this->conditionPool,
            $this->actionPool,
            new TypeMenu(
                $this->triggerEventSource,
                $this->conditionPool,
                $this->actionPool,
                $typeLabels ?? new TypeLabels(),
                new ConditionMenu($typeLabels ?? new TypeLabels(), new MenuGroups()),
                new MenuGroups()
            ),
            $this->segmentOptions,
            [],
            $this->createStub(JsonHelper::class),
            $this->createStub(DirectoryHelper::class)
        );
    }

    /**
     * @param int[] $customerIds
     */
    private function stubCondition(array $paramFields): ConditionInterface
    {
        $condition = $this->createStub(ConditionInterface::class);
        $condition->method('getParamFields')->willReturn($paramFields);
        return $condition;
    }

    private function stubAction(array $paramFields): ActionInterface
    {
        $action = $this->createStub(ActionInterface::class);
        $action->method('getParamFields')->willReturn($paramFields);
        return $action;
    }

    private function triggerCollectionWith(array $triggerEvents): TriggerCollection
    {
        $triggers = [];
        foreach ($triggerEvents as $triggerEvent) {
            $trigger = $this->createStub(CampaignTrigger::class);
            $trigger->method('getTriggerEvent')->willReturn($triggerEvent);
            $triggers[] = $trigger;
        }

        $collection = $this->createStub(TriggerCollection::class);
        $collection->method('addCampaignFilter');
        $collection->method('getIterator')->willReturn(new \ArrayIterator($triggers));

        return $collection;
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testHasCampaignFalseWhenNoneRegistered(): void
    {
        $this->registry->method('registry')->willReturnMap([['ordo_campaign', null]]);

        self::assertFalse($this->makeBlock()->hasCampaign());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testHasCampaignFalseForUnsavedCampaign(): void
    {
        $campaign = $this->createStub(Campaign::class);
        $campaign->method('getEntityId')->willReturn(null);
        $this->registry->method('registry')->willReturnMap([['ordo_campaign', $campaign]]);

        self::assertFalse($this->makeBlock()->hasCampaign());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetTriggerEventLabelsMapsValueToLabel(): void
    {
        self::assertSame(['order_placed' => 'Order Placed'], $this->makeBlock()->getTriggerEventLabels());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetTriggerEventTypesReturnsOptionValues(): void
    {
        self::assertSame(['order_placed'], $this->makeBlock()->getTriggerEventTypes());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetConditionTypesReturnsPoolAvailableTypesPlusGroup(): void
    {
        // 'group' is a reserved pseudo-type (no ConditionPool class) the canvas still needs to
        // offer, same as 'split' for actions.
        self::assertSame(['order_total_gte', 'tag', 'group'], $this->makeBlock()->getConditionTypes());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetTriggerEventLabelsKeepsBothEntriesWhenMultipleOptionsExist(): void
    {
        $this->triggerEventSource = $this->createStub(TriggerEvent::class);
        $this->triggerEventSource->method('toOptionArray')->willReturn([
            ['value' => 'order_placed', 'label' => __('Order Placed')],
            ['value' => 'cart_abandoned', 'label' => __('Cart Abandoned')],
        ]);

        self::assertSame(
            ['order_placed' => 'Order Placed', 'cart_abandoned' => 'Cart Abandoned'],
            $this->makeBlock()->getTriggerEventLabels()
        );
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetConditionTypeLabelsMapsTypeToLabel(): void
    {
        self::assertSame(
            ['order_total_gte' => 'Order value', 'tag' => 'Tag', 'group' => 'Group of conditions'],
            $this->makeBlock()->getConditionTypeLabels()
        );
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetActionTypeLabelsMapsTypeToLabel(): void
    {
        self::assertSame(
            ['send_email' => 'Send Email', 'add_tag' => 'Add a tag', 'split' => 'A/B Split Test'],
            $this->makeBlock()->getActionTypeLabels()
        );
    }

    /**
     * 'split' is a reserved pseudo-type CampaignDispatcher::runSplit() intercepts before the
     * ActionPool lookup (same shape as the 'group' condition type) - it must still appear in the
     * Flow canvas's own action type list, even though ActionPool itself never registers it, or
     * an admin could never add one.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testGetActionTypesAppendsTheReservedSplitPseudoType(): void
    {
        self::assertSame(['send_email', 'add_tag', 'split'], $this->makeBlock()->getActionTypes());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetFlowDataJsonReturnsEmptyObjectWithoutCampaign(): void
    {
        $this->registry->method('registry')->willReturn(null);

        self::assertSame('{}', $this->makeBlock()->getFlowDataJson());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetFlowDataJsonChainsTriggerConditionAndAction(): void
    {
        $campaign = $this->createStub(Campaign::class);
        $campaign->method('getEntityId')->willReturn(3);
        $this->registry->method('registry')->willReturnMap([['ordo_campaign', $campaign]]);

        $this->triggerCollectionFactory->method('create')->willReturn($this->triggerCollectionWith(['order_placed']));

        $condition = $this->createStub(CampaignCondition::class);
        $condition->method('getType')->willReturn('order_total_gte');
        $condition->method('getParamsJson')->willReturn('{"amount":"100"}');
        $conditionCollection = $this->createStub(ConditionCollection::class);
        $conditionCollection->method('addCampaignFilter');
        $conditionCollection->method('getIterator')->willReturn(new \ArrayIterator([$condition]));
        $this->conditionCollectionFactory->method('create')->willReturn($conditionCollection);

        $action = $this->createStub(CampaignAction::class);
        $action->method('getType')->willReturn('add_tag');
        $action->method('getParamsJson')->willReturn('{"tag":"vip"}');
        $action->method('getDelayMinutes')->willReturn(1440);
        $actionCollection = $this->createStub(ActionCollection::class);
        $actionCollection->method('addCampaignFilter');
        $actionCollection->method('setOrder');
        $actionCollection->method('getIterator')->willReturn(new \ArrayIterator([$action]));
        $this->actionCollectionFactory->method('create')->willReturn($actionCollection);

        $json = $this->makeBlock()->getFlowDataJson();
        $data = json_decode($json, true)['drawflow']['Home']['data'];

        self::assertCount(3, $data);
        self::assertStringContainsString('order_placed', $data[1]['html']);
        self::assertStringContainsString('order_total_gte', $data[2]['html']);
        self::assertStringContainsString('{"amount":"100"}', $data[2]['html']);
        self::assertStringContainsString('add_tag', $data[3]['html']);
        self::assertStringContainsString('{"tag":"vip"}', $data[3]['html']);
        self::assertStringContainsString('data-field="delay_minutes" value="1440"', $data[3]['html']);

        // trigger has no input
        self::assertSame([], $data[1]['inputs']);

        // trigger -> condition
        self::assertSame('2', $data[1]['outputs']['output_1']['connections'][0]['node']);
        // condition -> action
        self::assertSame('3', $data[2]['outputs']['output_1']['connections'][0]['node']);
        // action has no downstream
        self::assertSame([], $data[3]['outputs']['output_1']['connections']);
    }

    /**
     * A saved condition group loads as a 'group' node carrying its {logic, conditions} params,
     * and - since that node is drawn wider - the actions start further right. All conditions stand in
     * one column, because each of them is connected to the trigger and to the action.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testGetFlowDataJsonLoadsAConditionGroupAndLeavesRoomAfterIt(): void
    {
        $campaign = $this->createStub(Campaign::class);
        $campaign->method('getEntityId')->willReturn(3);
        $this->registry->method('registry')->willReturnMap([['ordo_campaign', $campaign]]);

        $this->triggerCollectionFactory->method('create')->willReturn($this->triggerCollectionWith(['order_placed']));

        $groupParams = '{"logic":"any","conditions":[{"type":"tag","params":{"tags":["vip"]}}]}';
        $group = $this->createStub(CampaignCondition::class);
        $group->method('getType')->willReturn('group');
        $group->method('getParamsJson')->willReturn($groupParams);
        $plain = $this->createStub(CampaignCondition::class);
        $plain->method('getType')->willReturn('order_total_gte');
        $plain->method('getParamsJson')->willReturn('{}');
        $conditionCollection = $this->createStub(ConditionCollection::class);
        $conditionCollection->method('addCampaignFilter');
        $conditionCollection->method('getIterator')->willReturn(new \ArrayIterator([$plain, $group, $plain]));
        $this->conditionCollectionFactory->method('create')->willReturn($conditionCollection);

        $actionCollection = $this->createStub(ActionCollection::class);
        $actionCollection->method('addCampaignFilter');
        $actionCollection->method('setOrder');
        $action = $this->createStub(CampaignAction::class);
        $action->method('getType')->willReturn('add_tag');
        $action->method('getParamsJson')->willReturn('{}');
        $actionCollection->method('getIterator')->willReturn(new \ArrayIterator([$action]));
        $this->actionCollectionFactory->method('create')->willReturn($actionCollection);

        $data = json_decode($this->makeBlock()->getFlowDataJson(), true)['drawflow']['Home']['data'];

        self::assertStringContainsString('<option value="group" selected="selected">', $data[3]['html']);
        self::assertStringContainsString($groupParams, $data[3]['html']);
        self::assertSame(
            [[60, 60], [320, 150], [320, 310], [320, 470], [660, 150]],
            array_map(static fn (array $node): array => [$node['pos_x'], $node['pos_y']], array_values($data))
        );
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetFlowDataJsonConnectsTriggerDirectlyToActionsWhenNoConditions(): void
    {
        $campaign = $this->createStub(Campaign::class);
        $campaign->method('getEntityId')->willReturn(4);
        $this->registry->method('registry')->willReturnMap([['ordo_campaign', $campaign]]);

        $this->triggerCollectionFactory->method('create')->willReturn($this->triggerCollectionWith(['order_placed']));

        $emptyConditionCollection = $this->createStub(ConditionCollection::class);
        $emptyConditionCollection->method('addCampaignFilter');
        $emptyConditionCollection->method('getIterator')->willReturn(new \ArrayIterator([]));
        $this->conditionCollectionFactory->method('create')->willReturn($emptyConditionCollection);

        $action = $this->createStub(CampaignAction::class);
        $action->method('getType')->willReturn('send_email');
        $action->method('getParamsJson')->willReturn('{}');
        $action->method('getDelayMinutes')->willReturn(0);
        $actionCollection = $this->createStub(ActionCollection::class);
        $actionCollection->method('addCampaignFilter');
        $actionCollection->method('setOrder');
        $actionCollection->method('getIterator')->willReturn(new \ArrayIterator([$action]));
        $this->actionCollectionFactory->method('create')->willReturn($actionCollection);

        $json = $this->makeBlock()->getFlowDataJson();
        $data = json_decode($json, true)['drawflow']['Home']['data'];

        self::assertCount(2, $data);
        self::assertSame('2', $data[1]['outputs']['output_1']['connections'][0]['node']);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetFlowDataJsonConnectsMultipleTriggersToSameCondition(): void
    {
        $campaign = $this->createStub(Campaign::class);
        $campaign->method('getEntityId')->willReturn(5);
        $this->registry->method('registry')->willReturnMap([['ordo_campaign', $campaign]]);

        $this->triggerCollectionFactory->method('create')->willReturn(
            $this->triggerCollectionWith(['order_placed', 'order_placed'])
        );

        $condition = $this->createStub(CampaignCondition::class);
        $condition->method('getType')->willReturn('tag');
        $condition->method('getParamsJson')->willReturn('{}');
        $conditionCollection = $this->createStub(ConditionCollection::class);
        $conditionCollection->method('addCampaignFilter');
        $conditionCollection->method('getIterator')->willReturn(new \ArrayIterator([$condition]));
        $this->conditionCollectionFactory->method('create')->willReturn($conditionCollection);

        $emptyActionCollection = $this->createStub(ActionCollection::class);
        $emptyActionCollection->method('addCampaignFilter');
        $emptyActionCollection->method('setOrder');
        $emptyActionCollection->method('getIterator')->willReturn(new \ArrayIterator([]));
        $this->actionCollectionFactory->method('create')->willReturn($emptyActionCollection);

        $json = $this->makeBlock()->getFlowDataJson();
        $data = json_decode($json, true)['drawflow']['Home']['data'];

        // two trigger nodes + one condition node
        self::assertCount(3, $data);
        self::assertSame([], $data[1]['inputs']);
        self::assertSame([], $data[2]['inputs']);

        // both triggers connect to the single condition node (id 3)
        self::assertSame('3', $data[1]['outputs']['output_1']['connections'][0]['node']);
        self::assertSame('3', $data[2]['outputs']['output_1']['connections'][0]['node']);
    }

    /**
     * Regression for a full-repo /simplify finding: getConditionTypeLabels()/
     * getActionTypeLabels() used to be called once per condition/action row inside
     * getFlowDataJson()'s own loop, each rebuilding its whole type=>label map (one
     * conditionLabel()/actionLabel() call per pool type) from scratch every time. With 2
     * condition rows and 2 action rows but a 2-type condition pool and a 2-type action pool
     * (and the 'group' and 'split' pseudo-types, so 3 of each), each TypeLabels method must now be called exactly once per type total (one
     * hoisted map build) - not once per type per row.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testGetFlowDataJsonBuildsEachTypeLabelMapOnceNotOncePerRow(): void
    {
        $campaign = $this->createStub(Campaign::class);
        $campaign->method('getEntityId')->willReturn(6);
        $this->registry->method('registry')->willReturnMap([['ordo_campaign', $campaign]]);

        $emptyTriggerCollection = $this->createStub(TriggerCollection::class);
        $emptyTriggerCollection->method('addCampaignFilter');
        $emptyTriggerCollection->method('getIterator')->willReturn(new \ArrayIterator([]));
        $this->triggerCollectionFactory->method('create')->willReturn($emptyTriggerCollection);

        $firstCondition = $this->createStub(CampaignCondition::class);
        $firstCondition->method('getType')->willReturn('order_total_gte');
        $firstCondition->method('getParamsJson')->willReturn('{}');
        $secondCondition = $this->createStub(CampaignCondition::class);
        $secondCondition->method('getType')->willReturn('tag');
        $secondCondition->method('getParamsJson')->willReturn('{}');
        $conditionCollection = $this->createStub(ConditionCollection::class);
        $conditionCollection->method('addCampaignFilter');
        $conditionCollection->method('getIterator')
            ->willReturn(new \ArrayIterator([$firstCondition, $secondCondition]));
        $this->conditionCollectionFactory->method('create')->willReturn($conditionCollection);

        $firstAction = $this->createStub(CampaignAction::class);
        $firstAction->method('getType')->willReturn('add_tag');
        $firstAction->method('getParamsJson')->willReturn('{}');
        $firstAction->method('getDelayMinutes')->willReturn(0);
        $secondAction = $this->createStub(CampaignAction::class);
        $secondAction->method('getType')->willReturn('send_email');
        $secondAction->method('getParamsJson')->willReturn('{}');
        $secondAction->method('getDelayMinutes')->willReturn(0);
        $actionCollection = $this->createStub(ActionCollection::class);
        $actionCollection->method('addCampaignFilter');
        $actionCollection->method('setOrder');
        $actionCollection->method('getIterator')->willReturn(new \ArrayIterator([$firstAction, $secondAction]));
        $this->actionCollectionFactory->method('create')->willReturn($actionCollection);

        $typeLabels = $this->createMock(TypeLabels::class);
        $typeLabels->expects(self::exactly(3))->method('conditionLabel')->willReturn('Condition Label');
        $typeLabels->expects(self::exactly(3))->method('actionLabel')->willReturn('Action Label');

        $this->makeBlock($typeLabels)->getFlowDataJson();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetFlowDataJsonChainsSecondActionToFirstNotToUpstream(): void
    {
        $campaign = $this->createStub(Campaign::class);
        $campaign->method('getEntityId')->willReturn(6);
        $this->registry->method('registry')->willReturnMap([['ordo_campaign', $campaign]]);

        $this->triggerCollectionFactory->method('create')->willReturn($this->triggerCollectionWith(['order_placed']));

        $emptyConditionCollection = $this->createStub(ConditionCollection::class);
        $emptyConditionCollection->method('addCampaignFilter');
        $emptyConditionCollection->method('getIterator')->willReturn(new \ArrayIterator([]));
        $this->conditionCollectionFactory->method('create')->willReturn($emptyConditionCollection);

        $firstAction = $this->createStub(CampaignAction::class);
        $firstAction->method('getType')->willReturn('add_tag');
        $firstAction->method('getParamsJson')->willReturn('{}');
        $firstAction->method('getDelayMinutes')->willReturn(0);

        $secondAction = $this->createStub(CampaignAction::class);
        $secondAction->method('getType')->willReturn('send_email');
        $secondAction->method('getParamsJson')->willReturn('{}');
        $secondAction->method('getDelayMinutes')->willReturn(0);

        $actionCollection = $this->createStub(ActionCollection::class);
        $actionCollection->method('addCampaignFilter');
        $actionCollection->method('setOrder');
        $actionCollection->method('getIterator')->willReturn(new \ArrayIterator([$firstAction, $secondAction]));
        $this->actionCollectionFactory->method('create')->willReturn($actionCollection);

        $json = $this->makeBlock()->getFlowDataJson();
        $data = json_decode($json, true)['drawflow']['Home']['data'];

        // trigger (1) -> first action (2) -> second action (3), not trigger -> both actions.
        self::assertCount(3, $data);
        self::assertSame('2', $data[1]['outputs']['output_1']['connections'][0]['node']);
        self::assertSame('3', $data[2]['outputs']['output_1']['connections'][0]['node']);
        self::assertSame([], $data[3]['outputs']['output_1']['connections']);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetFieldsConfigListsScheduledTriggerFields(): void
    {
        $config = $this->makeBlock()->getFieldsConfig();

        self::assertSame('scheduled_at', $config['trigger']['scheduled_at'][0]['name']);
        self::assertSame('cron_expression', $config['trigger']['recurring_schedule'][0]['name']);
        // The admin types the expression in store time, and the scanner runs every 5 minutes -
        // the field has to say both.
        self::assertSame('Cron expression (store timezone)', $config['trigger']['recurring_schedule'][0]['label']);
        self::assertSame(
            'Standard 5-field cron, e.g. "0 8 * * 1" for every Monday at 08:00. Checked every'
            . ' 5 minutes, so it fires up to 5 minutes after the matching time.',
            $config['trigger']['recurring_schedule'][0]['notice']
        );
        self::assertSame('date_source', $config['trigger']['customer_anniversary'][0]['name']);
        self::assertSame(
            ['dob', 'registration', 'first_order'],
            array_keys($config['trigger']['customer_anniversary'][0]['options'])
        );
        self::assertSame('segment_id', $config['trigger']['segment_blast'][0]['name']);
        self::assertSame([3 => 'VIP customers'], $config['trigger']['segment_blast'][0]['options']);
        self::assertSame('scheduled_at', $config['trigger']['segment_blast'][1]['name']);
        self::assertSame(
            'Leave blank to start at the next check (every 5 minutes). Format: YYYY-MM-DD HH:MM:SS, e.g. '
            . '2026-11-28 09:00:00. Each customer in the segment gets the campaign once, also those who join later.',
            $config['trigger']['segment_blast'][1]['notice']
        );
        self::assertArrayHasKey('segment_joined', $config['trigger']);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetFlowDataJsonRendersTriggerFieldsContainerAndParams(): void
    {
        $campaign = $this->createStub(Campaign::class);
        $campaign->method('getEntityId')->willReturn(6);
        $this->registry->method('registry')->willReturnMap([['ordo_campaign', $campaign]]);

        $trigger = $this->createStub(CampaignTrigger::class);
        $trigger->method('getTriggerEvent')->willReturn('scheduled_at');
        $trigger->method('getParamsJson')->willReturn('{"scheduled_at":"2026-11-28 09:00:00"}');
        $collection = $this->createStub(TriggerCollection::class);
        $collection->method('addCampaignFilter');
        $collection->method('getIterator')->willReturn(new \ArrayIterator([$trigger]));
        $this->triggerCollectionFactory->method('create')->willReturn($collection);

        $emptyConditionCollection = $this->createStub(ConditionCollection::class);
        $emptyConditionCollection->method('addCampaignFilter');
        $emptyConditionCollection->method('getIterator')->willReturn(new \ArrayIterator([]));
        $this->conditionCollectionFactory->method('create')->willReturn($emptyConditionCollection);

        $emptyActionCollection = $this->createStub(ActionCollection::class);
        $emptyActionCollection->method('addCampaignFilter');
        $emptyActionCollection->method('setOrder');
        $emptyActionCollection->method('getIterator')->willReturn(new \ArrayIterator([]));
        $this->actionCollectionFactory->method('create')->willReturn($emptyActionCollection);

        $json = $this->makeBlock()->getFlowDataJson();
        $data = json_decode($json, true)['drawflow']['Home']['data'];
        $html = $data[1]['html'];

        self::assertStringContainsString('data-params="{"scheduled_at":"2026-11-28 09:00:00"}"', $html);
        self::assertStringContainsString('ordo-flow-fields', $html);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetFieldsConfigJsonEncodesTheSameConfig(): void
    {
        $block = $this->makeBlock();

        self::assertSame(
            json_encode($block->getFieldsConfig(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT),
            $block->getFieldsConfigJson()
        );
    }

    /**
     * Regression test for a real stored-XSS finding: getFieldsConfigJson()/getFlowDataJson() are
     * embedded raw (@noEscape) inside a <script> block in flow.phtml, so a literal "</script>"
     * anywhere in admin-authored text reaching this JSON (e.g. a content block's own name) must
     * never survive un-escaped, or it closes the script tag early and lets the rest be parsed as
     * HTML/JS in the admin's own session.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testGetFlowDataJsonEscapesClosingScriptTagInNodeText(): void
    {
        $campaign = $this->createStub(Campaign::class);
        $campaign->method('getEntityId')->willReturn(5);
        $this->registry->method('registry')->willReturnMap([['ordo_campaign', $campaign]]);

        $this->triggerCollectionFactory->method('create')->willReturn($this->triggerCollectionWith(['order_placed']));

        $action = $this->createStub(CampaignAction::class);
        $action->method('getType')->willReturn('add_tag');
        $action->method('getParamsJson')->willReturn('{"tag":"</script><script>alert(1)</script>"}');
        $action->method('getDelayMinutes')->willReturn(0);
        $actionCollection = $this->createStub(ActionCollection::class);
        $actionCollection->method('addCampaignFilter');
        $actionCollection->method('setOrder');
        $actionCollection->method('getIterator')->willReturn(new \ArrayIterator([$action]));
        $this->actionCollectionFactory->method('create')->willReturn($actionCollection);

        $conditionCollection = $this->createStub(ConditionCollection::class);
        $conditionCollection->method('addCampaignFilter');
        $conditionCollection->method('getIterator')->willReturn(new \ArrayIterator([]));
        $this->conditionCollectionFactory->method('create')->willReturn($conditionCollection);

        $json = $this->makeBlock()->getFlowDataJson();

        self::assertStringNotContainsString('</script>', $json);
        $data = json_decode($json, true)['drawflow']['Home']['data'];
        self::assertStringContainsString('alert(1)', $data[2]['html']);
    }

    /**
     * getFieldsConfig()'s own job for conditions/actions is now just "ask the pool for this
     * type's own getParamFields()" - this is the one test proving that pass-through, rather than
     * re-testing any specific type's field content (see each condition/action class's own
     * *Test.php for that).
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testGetFieldsConfigReadsEachTypeDirectlyFromItsOwnPoolEntry(): void
    {
        $this->conditionPool->method('get')->willReturnMap([
            ['order_total_gte', $this->stubCondition([['name' => 'amount', 'label' => 'Minimum order total']])],
            ['tag', $this->stubCondition([['name' => 'tags', 'label' => 'Tags', 'type' => 'tag_multiselect']])],
        ]);
        $this->actionPool->method('get')->willReturnMap([
            ['add_tag', $this->stubAction([['name' => 'tags', 'label' => 'Tags', 'type' => 'tag_multiselect']])],
            ['send_email', $this->stubAction([['name' => 'template', 'label' => 'Email template']])],
        ]);

        $config = $this->makeBlock()->getFieldsConfig();

        self::assertSame([['name' => 'amount', 'label' => 'Minimum order total']], $config['condition']['order_total_gte']);
        self::assertSame(
            [['name' => 'tags', 'label' => 'Tags', 'type' => 'tag_multiselect']],
            $config['condition']['tag']
        );
        self::assertSame([['name' => 'template', 'label' => 'Email template']], $config['action']['send_email']);
    }

    /**
     * A type the pool doesn't resolve (a custom condition/action a store added with no
     * getParamFields() override, or simply not configured in this test) gets an empty field
     * list - it still works via the JSON fallback field every node has, just with no dedicated
     * inputs.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testGetFieldsConfigIsEmptyForATypeThePoolDoesNotResolve(): void
    {
        $config = $this->makeBlock()->getFieldsConfig();

        self::assertSame([], $config['condition']['order_total_gte']);
        self::assertSame([], $config['action']['send_email']);
    }

    /**
     * 'split' has no ActionPool entry at all (CampaignDispatcher::runSplit() intercepts it
     * directly) - its field descriptor comes from ActionPool::splitActionFields() instead of a
     * pool lookup.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testGetFieldsConfigDescribesSplitAsAVariantListField(): void
    {
        $config = $this->makeBlock()->getFieldsConfig()['action']['split'];

        self::assertSame('variants', $config[0]['name']);
        self::assertSame('variant_list', $config[0]['type']);
    }

    /**
     * campaign-flow-editor.js reads these nodes back by their exact classes, data-* attributes
     * and Drawflow keys, so the whole node is pinned here, not just fragments of it.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testGetFlowDataJsonBuildsTheExactNodesTheFlowEditorReads(): void
    {
        $campaign = $this->createStub(Campaign::class);
        $campaign->method('getEntityId')->willReturn(3);
        $this->registry->method('registry')->willReturnMap([['ordo_campaign', $campaign]]);

        $triggers = [];
        foreach ([['order_placed', '{"k":"v"}'], ['order_placed', 'not json']] as [$event, $paramsJson]) {
            $trigger = $this->createStub(CampaignTrigger::class);
            $trigger->method('getTriggerEvent')->willReturn($event);
            $trigger->method('getParamsJson')->willReturn($paramsJson);
            $triggers[] = $trigger;
        }
        $triggerCollection = $this->createMock(TriggerCollection::class);
        $triggerCollection->expects(self::once())->method('addCampaignFilter')->with(3);
        $triggerCollection->method('getIterator')->willReturn(new \ArrayIterator($triggers));
        $this->triggerCollectionFactory->method('create')->willReturn($triggerCollection);

        $condition = $this->createStub(CampaignCondition::class);
        $condition->method('getType')->willReturn('tag');
        $condition->method('getParamsJson')->willReturn('{"amount":"100"}');
        $conditionCollection = $this->createMock(ConditionCollection::class);
        $conditionCollection->expects(self::once())->method('addCampaignFilter')->with(3);
        $conditionCollection->method('getIterator')->willReturn(new \ArrayIterator([$condition]));
        $this->conditionCollectionFactory->method('create')->willReturn($conditionCollection);

        $actions = [];
        foreach ([['add_tag', '{"tag":"vip"}', 1440, 31], ['send_email', '{}', 0, 32]] as [$type, $paramsJson, $delay, $id]) {
            $action = $this->createStub(CampaignAction::class);
            $action->method('getType')->willReturn($type);
            $action->method('getParamsJson')->willReturn($paramsJson);
            $action->method('getDelayMinutes')->willReturn($delay);
            $action->method('getEntityId')->willReturn($id);
            $actions[] = $action;
        }
        $actionCollection = $this->createMock(ActionCollection::class);
        $actionCollection->expects(self::once())->method('addCampaignFilter')->with(3);
        $actionCollection->expects(self::once())->method('setOrder')->with('sort_order', 'ASC');
        $actionCollection->method('getIterator')->willReturn(new \ArrayIterator($actions));
        $this->actionCollectionFactory->method('create')->willReturn($actionCollection);

        $block = $this->makeBlock(null, true);
        $data = json_decode($block->getFlowDataJson(), true)['drawflow']['Home']['data'];

        $options = static function (array $labels, string $selected): string {
            $html = '';
            foreach ($labels as $type => $label) {
                $html .= '<option value="{a:' . $type . '}"' . ($type === $selected ? ' selected="selected"' : '')
                    . '>{h:' . $label . '}</option>';
            }
            return $html;
        };
        $head = static fn (string $label): string => '<div class="ordo-flow-node-head"><span>{h:' . $label . '}</span>'
            . ($label === 'Action' ? '<button type="button" class="ordo-flow-test-send" '
                . 'title="{a:Send a test message using this node’s current fields}">{h:Send test}</button>' : '')
            . '<button type="button" class="ordo-flow-duplicate" title="{a:Duplicate}" '
            . 'aria-label="{a:Duplicate}">&#10697;</button>'
            . '<button type="button" class="ordo-flow-delete" title="{a:Remove}" '
            . 'aria-label="{a:Remove}">&times;</button></div>';
        $triggerHtml = static fn (string $params): string => '<div class="ordo-flow-node" data-kind="trigger" '
            . 'data-params="{a:' . $params . '}">' . $head('Trigger')
            . '<select class="ordo-flow-type-select">' . $options(['order_placed' => 'Order Placed'], 'order_placed')
            . '</select><div class="ordo-flow-fields"></div></div>';
        $actionHtml = static fn (string $params, string $type, int $delay, int $id): string => '<div class="ordo-flow-node" '
            . 'data-kind="{a:action}" data-params="{a:' . $params . '}">' . $head('Action')
            . '<select class="ordo-flow-type-select">' . $options($block->getActionTypeLabels(), $type) . '</select>'
            . '<label class="ordo-flow-field-label">{h:Delay (minutes)}</label>'
            . '<input type="text" class="ordo-flow-field-input" data-field="delay_minutes" value="{a:' . $delay . '}">'
            . '<input type="hidden" data-field="action_id" value="' . $id . '">'
            . '<div class="ordo-flow-fields"></div></div>';
        $node = static fn (int $id, string $name, string $html, int $x, int $y, array $inputs, array $outputs): array => [
            'id' => $id,
            'name' => $name,
            'data' => [],
            'class' => $name,
            'html' => $html,
            'typenode' => false,
            'inputs' => $inputs,
            'outputs' => ['output_1' => ['connections' => $outputs]],
            'pos_x' => $x,
            'pos_y' => $y,
        ];
        $in = static fn (string ...$from): array => ['input_1' => ['connections' => array_map(
            static fn (string $id): array => ['node' => $id, 'input' => 'output_1'],
            $from
        )]];
        $out = static fn (string $to): array => [['node' => $to, 'output' => 'input_1']];

        self::assertSame([
            1 => $node(1, 'ordo-flow-trigger', $triggerHtml('{"k":"v"}'), 60, 60, [], $out('3')),
            2 => $node(2, 'ordo-flow-trigger', $triggerHtml('[]'), 60, 220, [], $out('3')),
            3 => $node(
                3,
                'ordo-flow-condition',
                '<div class="ordo-flow-node" data-kind="{a:condition}" data-params="{a:{"amount":"100"}}">'
                    . $head('Condition') . '<select class="ordo-flow-type-select">'
                    . $options($block->getConditionTypeLabels(), 'tag')
                    . '</select><div class="ordo-flow-fields"></div></div>',
                320,
                150,
                $in('1', '2'),
                $out('4')
            ),
            4 => $node(4, 'ordo-flow-action', $actionHtml('{"tag":"vip"}', 'add_tag', 1440, 31), 580, 150, $in('3'), $out('5')),
            5 => $node(5, 'ordo-flow-action', $actionHtml('[]', 'send_email', 0, 32), 840, 150, $in('4'), []),
        ], $data);
    }

    /**
     * Both JSON blobs are printed raw inside a <script> block, so every HTML-significant
     * character must come out as a JSON unicode escape.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testBothJsonBlobsEscapeEveryHtmlSignificantCharacter(): void
    {
        $dangerous = '<a> & ' . "'b'" . ' "c"';
        $this->segmentOptions = $this->createStub(SegmentOptions::class);
        $this->segmentOptions->method('toOptionArray')->willReturn([['value' => 3, 'label' => $dangerous]]);

        $campaign = $this->createStub(Campaign::class);
        $campaign->method('getEntityId')->willReturn(3);
        $this->registry->method('registry')->willReturnMap([['ordo_campaign', $campaign]]);
        $this->triggerCollectionFactory->method('create')->willReturn($this->triggerCollectionWith([]));
        $condition = $this->createStub(CampaignCondition::class);
        $condition->method('getType')->willReturn('tag');
        $condition->method('getParamsJson')->willReturn((string) json_encode(['tag' => $dangerous]));
        $conditionCollection = $this->createStub(ConditionCollection::class);
        $conditionCollection->method('getIterator')->willReturn(new \ArrayIterator([$condition]));
        $this->conditionCollectionFactory->method('create')->willReturn($conditionCollection);
        $actionCollection = $this->createStub(ActionCollection::class);
        $actionCollection->method('getIterator')->willReturn(new \ArrayIterator([]));
        $this->actionCollectionFactory->method('create')->willReturn($actionCollection);

        $block = $this->makeBlock();
        $blobs = ['fields config' => $block->getFieldsConfigJson(), 'flow data' => $block->getFlowDataJson()];
        foreach ($blobs as $name => $json) {
            foreach (['<', '>', '&', "'", '"'] as $char) {
                $unicodeEscape = chr(92) . 'u' . sprintf('%04X', ord($char));
                self::assertStringContainsString($unicodeEscape, $json, $name . ': ' . $char);
            }
            self::assertDoesNotMatchRegularExpression('/[<>&\']/', $json, $name);
        }
    }
}
