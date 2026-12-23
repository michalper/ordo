<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\Segment;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Ordo\Automation\Api\Campaign\ConditionInterface;
use Ordo\Automation\Model\Campaign\ConditionPool;
use Ordo\Automation\Model\ResourceModel\Segment as SegmentResource;
use Ordo\Automation\Model\ResourceModel\Segment\Condition as SegmentConditionResource;
use Ordo\Automation\Model\ResourceModel\Segment\Condition\Collection as SegmentConditionCollection;
use Ordo\Automation\Model\ResourceModel\Segment\Condition\CollectionFactory as SegmentConditionCollectionFactory;
use Ordo\Automation\Model\ResourceModel\Segment\Website as SegmentWebsiteResource;
use Ordo\Automation\Model\ResourceModel\Segment\Website\Collection as SegmentWebsiteCollection;
use Ordo\Automation\Model\ResourceModel\Segment\Website\CollectionFactory as SegmentWebsiteCollectionFactory;
use Ordo\Automation\Model\Segment;
use Ordo\Automation\Model\Segment\ConditionRowsNormalizer;
use Ordo\Automation\Model\Segment\SegmentSaveProcessor;
use Ordo\Automation\Model\SegmentCondition;
use Ordo\Automation\Model\SegmentConditionFactory;
use Ordo\Automation\Model\SegmentFactory;
use Ordo\Automation\Model\SegmentWebsite;
use Ordo\Automation\Model\SegmentWebsiteFactory;
use Ordo\Automation\Model\Shared\WebsiteScopeSaver;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

class SegmentSaveProcessorTest extends TestCase
{
    private ConditionPool $conditionPool;
    private SegmentFactory $segmentFactory;
    private SegmentResource $segmentResource;
    private SegmentConditionFactory $segmentConditionFactory;
    private SegmentConditionResource $segmentConditionResource;
    private SegmentConditionCollectionFactory $segmentConditionCollectionFactory;
    private SegmentWebsiteFactory $segmentWebsiteFactory;
    private SegmentWebsiteResource $segmentWebsiteResource;
    private SegmentWebsiteCollectionFactory $segmentWebsiteCollectionFactory;
    private ResourceConnection $resourceConnection;

    protected function setUp(): void
    {
        $this->conditionPool = $this->createStub(ConditionPool::class);
        $this->conditionPool->method('get')->willReturnCallback(
            fn (string $type) => $this->stubConditionFields()[$type] ?? null
        );
        $this->segmentFactory = $this->createMock(SegmentFactory::class);
        $this->segmentResource = $this->createMock(SegmentResource::class);
        $this->segmentConditionFactory = $this->createMock(SegmentConditionFactory::class);
        $this->segmentConditionResource = $this->createMock(SegmentConditionResource::class);
        $this->segmentConditionCollectionFactory = $this->createStub(SegmentConditionCollectionFactory::class);
        $this->segmentWebsiteFactory = $this->createMock(SegmentWebsiteFactory::class);
        $this->segmentWebsiteResource = $this->createMock(SegmentWebsiteResource::class);
        $this->segmentWebsiteCollectionFactory = $this->createStub(SegmentWebsiteCollectionFactory::class);
        $this->segmentWebsiteCollectionFactory->method('create')->willReturn($this->emptyWebsiteCollection());
        $this->resourceConnection = $this->createStub(ResourceConnection::class);
        $this->resourceConnection->method('getConnection')->willReturn(
            $this->createStub(AdapterInterface::class)
        );
    }

    /**
     * Every condition type any test in this file posts a row for - see
     * Model\Campaign\CampaignSaveProcessorTest's identical stubConditionFields() for the full
     * reasoning. 'group'/'tag' rows don't need real field metadata here: GroupRowNormalizer::toParamsJson()
     * never consults the pool at all, and the one 'tag' test only counts how many rows got
     * created, not their params content.
     *
     * @return array<string, ConditionInterface>
     */
    private function stubConditionFields(): array
    {
        return [
            'monetary_total_at_least' => $this->stubCondition([['name' => 'amount']]),
            'event_occurred' => $this->stubCondition([
                ['name' => 'event_type'],
                ['name' => 'event_key'],
                ['name' => 'within_days'],
            ]),
            'in_segment' => $this->stubCondition([['name' => 'segment_id']]),
            'loyalty_tier_at_least' => $this->stubCondition([['name' => 'tier']]),
            'reorder_cycle_at_risk' => $this->stubCondition([['name' => 'ratio_at_least']]),
            'churn_risk_at_least' => $this->stubCondition([['name' => 'churn_risk_ratio_at_least']]),
        ];
    }

    private function stubCondition(array $paramFields): ConditionInterface
    {
        $condition = $this->createStub(ConditionInterface::class);
        $condition->method('getParamFields')->willReturn($paramFields);
        return $condition;
    }

    private function makeProcessor(): SegmentSaveProcessor
    {
        return new SegmentSaveProcessor(
            new ConditionRowsNormalizer($this->conditionPool),
            $this->segmentFactory,
            $this->segmentResource,
            $this->segmentConditionFactory,
            $this->segmentConditionResource,
            $this->segmentConditionCollectionFactory,
            $this->segmentWebsiteFactory,
            $this->segmentWebsiteResource,
            $this->segmentWebsiteCollectionFactory,
            new WebsiteScopeSaver(),
            $this->resourceConnection
        );
    }

    private function emptyConditionCollection(): SegmentConditionCollection
    {
        $collection = $this->createStub(SegmentConditionCollection::class);
        $collection->method('addSegmentFilter')->willReturnSelf();
        $collection->method('getIterator')->willReturn(new \ArrayIterator([]));
        return $collection;
    }

    /**
     * @param SegmentWebsite[] $rows
     */
    private function makeWebsiteCollection(array $rows = []): SegmentWebsiteCollection
    {
        $collection = $this->createStub(SegmentWebsiteCollection::class);
        $collection->method('addSegmentFilter')->willReturnSelf();
        $collection->method('getIterator')->willReturn(new \ArrayIterator($rows));
        return $collection;
    }

    private function emptyWebsiteCollection(): SegmentWebsiteCollection
    {
        return $this->makeWebsiteCollection([]);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testTheStoredCountIsClearedBeforeTheConditionsAreWritten(): void
    {
        $calls = [];
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('beginTransaction')->willReturnCallback(
            static function () use (&$calls, $connection): AdapterInterface {
                $calls[] = 'begin';

                return $connection;
            }
        );
        $connection->method('update')->willReturnCallback(static function (mixed ...$args) use (&$calls): int {
            $calls[] = $args;

            return 1;
        });
        $this->resourceConnection = $this->createStub(ResourceConnection::class);
        $this->resourceConnection->method('getConnection')->willReturn($connection);
        $this->resourceConnection->method('getTableName')->willReturnCallback(
            static fn (string $name): string => 'pfx_' . $name
        );
        $segment = $this->createStub(Segment::class);
        $segment->method('getEntityId')->willReturn(7);
        $this->segmentFactory->method('create')->willReturn($segment);
        $this->segmentConditionCollectionFactory->method('create')->willReturn($this->emptyConditionCollection());
        $this->segmentConditionFactory->method('create')->willReturn($this->createStub(SegmentCondition::class));
        $this->segmentConditionResource->method('save')->willReturnCallback(
            function () use (&$calls): SegmentConditionResource {
                $calls[] = 'condition';

                return $this->segmentConditionResource;
            }
        );

        $this->makeProcessor()->process([
            'name' => 'VIP',
            'conditions' => ['conditions' => [['type' => 'monetary_total_at_least', 'amount' => '5']]],
        ]);

        self::assertSame([
            'begin',
            [
                'pfx_ordo_segment',
                ['audience_size_computed_at' => null, 'members_computed_at' => null],
                ['entity_id = ?' => 7],
            ],
            'condition',
        ], $calls);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testProcessSavesNewSegmentAndConditions(): void
    {
        $processor = $this->makeProcessor();

        $segment = $this->createMock(Segment::class);
        $segment->expects(self::once())->method('setName')->with('VIP customers');
        $segment->expects(self::once())->method('setEnabled')->with(true);
        $segment->expects(self::once())->method('setConditionLogic')->with('all');
        $segment->method('getEntityId')->willReturn(7);
        $this->segmentFactory->method('create')->willReturn($segment);
        $this->segmentResource->expects(self::once())->method('save')->with($segment);
        $this->segmentResource->expects(self::never())->method('load');

        $this->segmentConditionCollectionFactory->method('create')->willReturn($this->emptyConditionCollection());

        $condition = $this->createMock(SegmentCondition::class);
        $condition->expects(self::once())->method('setData')->with(self::callback(
            fn (array $data) => $data['segment_id'] === 7
                && $data['type'] === 'lifetime_spend'
                && json_decode($data['params'], true) === ['min' => '500']
                && $data['sort_order'] === 0
        ));
        $this->segmentConditionFactory->method('create')->willReturn($condition);
        $this->segmentConditionResource->expects(self::once())->method('save')->with($condition);

        $result = $processor->process([
            'entity_id' => 0,
            'name' => 'VIP customers',
            'enabled' => '1',
            'conditions' => ['conditions' => [['type' => 'lifetime_spend', 'params_json' => '{"min":"500"}']]],
        ]);

        self::assertSame($segment, $result);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testProcessLoadsExistingSegmentAndDeletesOldConditions(): void
    {
        $processor = $this->makeProcessor();

        $segment = $this->createMock(Segment::class);
        $segment->method('getEntityId')->willReturn(7);
        $this->segmentFactory->method('create')->willReturn($segment);
        $this->segmentResource->expects(self::once())->method('load')->with($segment, 7);

        $existingCondition = $this->createStub(SegmentCondition::class);
        $conditionCollection = $this->createStub(SegmentConditionCollection::class);
        $conditionCollection->method('addSegmentFilter')->willReturnSelf();
        $conditionCollection->method('getIterator')->willReturn(new \ArrayIterator([$existingCondition]));
        $this->segmentConditionCollectionFactory->method('create')->willReturn($conditionCollection);
        $this->segmentConditionResource->expects(self::once())->method('delete')->with($existingCondition);

        $processor->process(['entity_id' => 7, 'name' => 'VIP customers']);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testProcessSkipsConditionRowsWithoutType(): void
    {
        $processor = $this->makeProcessor();

        $segment = $this->createMock(Segment::class);
        $segment->method('getEntityId')->willReturn(1);
        $this->segmentFactory->method('create')->willReturn($segment);

        $this->segmentConditionCollectionFactory->method('create')->willReturn($this->emptyConditionCollection());

        $this->segmentConditionFactory->expects(self::never())->method('create');

        $processor->process(['conditions' => ['conditions' => [['type' => '']]]]);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testProcessDefaultsParamsToEmptyJsonObjectWhenAbsent(): void
    {
        $processor = $this->makeProcessor();

        $segment = $this->createMock(Segment::class);
        $segment->method('getEntityId')->willReturn(1);
        $this->segmentFactory->method('create')->willReturn($segment);

        $this->segmentConditionCollectionFactory->method('create')->willReturn($this->emptyConditionCollection());

        $condition = $this->createMock(SegmentCondition::class);
        $condition->expects(self::once())->method('setData')->with(self::callback(
            fn (array $data) => $data['params'] === '{}'
        ));
        $this->segmentConditionFactory->method('create')->willReturn($condition);

        $processor->process(['conditions' => ['conditions' => [['type' => 'has_tag']]]]);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testProcessMergesDedicatedFieldsOverParamsJson(): void
    {
        $processor = $this->makeProcessor();

        $segment = $this->createMock(Segment::class);
        $segment->method('getEntityId')->willReturn(1);
        $this->segmentFactory->method('create')->willReturn($segment);

        $this->segmentConditionCollectionFactory->method('create')->willReturn($this->emptyConditionCollection());

        $condition = $this->createMock(SegmentCondition::class);
        $condition->expects(self::once())->method('setData')->with(self::callback(
            // "amount" from the dedicated field wins over the stale "200" the JSON textarea
            // still had - same "dedicated fields win" precedence as
            // Model\Campaign\CampaignSaveProcessor::normalizeRowParams().
            fn (array $data) => json_decode($data['params'], true) === ['amount' => '500']
        ));
        $this->segmentConditionFactory->method('create')->willReturn($condition);

        $processor->process([
            'conditions' => ['conditions' => [[
                'type' => 'monetary_total_at_least',
                'params_json' => '{"amount":"200"}',
                'amount' => '500',
            ]]],
        ]);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testProcessPersistsEventOccurredConditionFields(): void
    {
        $processor = $this->makeProcessor();

        $segment = $this->createMock(Segment::class);
        $segment->method('getEntityId')->willReturn(1);
        $this->segmentFactory->method('create')->willReturn($segment);

        $this->segmentConditionCollectionFactory->method('create')->willReturn($this->emptyConditionCollection());

        $condition = $this->createMock(SegmentCondition::class);
        $condition->expects(self::once())->method('setData')->with(self::callback(
            fn (array $data) => json_decode($data['params'], true) === [
                'event_type' => 'cart_add',
                'event_key' => '24-MB01',
                'within_days' => '14',
            ]
        ));
        $this->segmentConditionFactory->method('create')->willReturn($condition);

        $processor->process([
            'conditions' => ['conditions' => [[
                'type' => 'event_occurred',
                'event_type' => 'cart_add',
                'event_key' => '24-MB01',
                'within_days' => '14',
                'params_json' => '',
            ]]],
        ]);
    }

    /**
     * Regression test: the merge used to consider every dedicated field across every type, not
     * just the ones the row's own type actually reads, because Magento_Ui's dynamicRows always
     * posts every field's current value even when switcherConfig hides it for that row's type -
     * mirrors Model\Campaign\CampaignSaveProcessorTest's own identical regression test.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testProcessDoesNotLeakUnrelatedDedicatedFieldsIntoARowsParams(): void
    {
        $processor = $this->makeProcessor();

        $segment = $this->createMock(Segment::class);
        $segment->method('getEntityId')->willReturn(1);
        $this->segmentFactory->method('create')->willReturn($segment);

        $condition = $this->createMock(SegmentCondition::class);
        $condition->expects(self::once())->method('setData')->with(self::callback(
            fn (array $data) => $data['type'] === 'monetary_total_at_least'
                && json_decode($data['params'], true) === ['amount' => '100']
        ));
        $this->segmentConditionFactory->method('create')->willReturn($condition);
        $this->segmentConditionCollectionFactory->method('create')->willReturn($this->emptyConditionCollection());

        $processor->process([
            'conditions' => ['conditions' => [[
                'type' => 'monetary_total_at_least',
                'amount' => '100',
                // Posted anyway by dynamicRows even though this row's own type never reads it -
                // a loyalty_tier_at_least-only field that must not leak into these saved params.
                'tier' => 'bronze',
                'params_json' => '',
            ]]],
        ]);
    }

    /**
     * Regression test for the ROADMAP.md "Group condition editor's JSON fallback ... no
     * validation feedback" work: in_segment/not_in_segment/loyalty_tier_at_least now have real
     * dedicated fields (segment_id/tier) instead of requiring a hand-typed params_json.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testProcessPersistsSegmentIdAndTierDedicatedFields(): void
    {
        $processor = $this->makeProcessor();

        $segment = $this->createMock(Segment::class);
        $segment->method('getEntityId')->willReturn(1);
        $this->segmentFactory->method('create')->willReturn($segment);

        $this->segmentConditionCollectionFactory->method('create')->willReturn($this->emptyConditionCollection());

        $inSegmentCondition = $this->createMock(SegmentCondition::class);
        $inSegmentCondition->expects(self::once())->method('setData')->with(self::callback(
            fn (array $data) => $data['type'] === 'in_segment'
                && json_decode($data['params'], true) === ['segment_id' => '3']
        ));
        $tierCondition = $this->createMock(SegmentCondition::class);
        $tierCondition->expects(self::once())->method('setData')->with(self::callback(
            fn (array $data) => $data['type'] === 'loyalty_tier_at_least'
                && json_decode($data['params'], true) === ['tier' => 'gold']
        ));
        $this->segmentConditionFactory->method('create')
            ->willReturnOnConsecutiveCalls($inSegmentCondition, $tierCondition);

        $processor->process([
            'conditions' => ['conditions' => [
                ['type' => 'in_segment', 'segment_id' => '3', 'params_json' => ''],
                ['type' => 'loyalty_tier_at_least', 'tier' => 'gold', 'params_json' => ''],
            ]],
        ]);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testProcessPersistsReorderCycleAtRiskRatioAtLeastDedicatedField(): void
    {
        $processor = $this->makeProcessor();

        $segment = $this->createMock(Segment::class);
        $segment->method('getEntityId')->willReturn(1);
        $this->segmentFactory->method('create')->willReturn($segment);

        $this->segmentConditionCollectionFactory->method('create')->willReturn($this->emptyConditionCollection());

        $condition = $this->createMock(SegmentCondition::class);
        $condition->expects(self::once())->method('setData')->with(self::callback(
            fn (array $data) => $data['type'] === 'reorder_cycle_at_risk'
                && json_decode($data['params'], true) === ['ratio_at_least' => '0.5']
        ));
        $this->segmentConditionFactory->method('create')->willReturn($condition);

        $processor->process([
            'conditions' => ['conditions' => [
                ['type' => 'reorder_cycle_at_risk', 'ratio_at_least' => '0.5', 'params_json' => ''],
            ]],
        ]);
    }

    /**
     * Regression test, same reasoning as the reorder_cycle_at_risk test above: churn_risk_at_least's
     * own dedicated field name is deliberately not "ratio_at_least" (see ADR 0045), so this confirms
     * the save pipeline reads/writes the field under its own distinct name correctly.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testProcessPersistsChurnRiskAtLeastRatioAtLeastDedicatedField(): void
    {
        $processor = $this->makeProcessor();

        $segment = $this->createMock(Segment::class);
        $segment->method('getEntityId')->willReturn(1);
        $this->segmentFactory->method('create')->willReturn($segment);

        $this->segmentConditionCollectionFactory->method('create')->willReturn($this->emptyConditionCollection());

        $condition = $this->createMock(SegmentCondition::class);
        $condition->expects(self::once())->method('setData')->with(self::callback(
            fn (array $data) => $data['type'] === 'churn_risk_at_least'
                && json_decode($data['params'], true) === ['churn_risk_ratio_at_least' => '1.2']
        ));
        $this->segmentConditionFactory->method('create')->willReturn($condition);

        $processor->process([
            'conditions' => ['conditions' => [
                ['type' => 'churn_risk_at_least', 'churn_risk_ratio_at_least' => '1.2', 'params_json' => ''],
            ]],
        ]);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testProcessSetsAnyConditionLogicWhenPosted(): void
    {
        $processor = $this->makeProcessor();

        $segment = $this->createMock(Segment::class);
        $segment->method('getEntityId')->willReturn(1);
        $segment->expects(self::once())->method('setConditionLogic')->with('any');
        $this->segmentFactory->method('create')->willReturn($segment);

        $this->segmentConditionCollectionFactory->method('create')->willReturn($this->emptyConditionCollection());

        $processor->process(['name' => 'Anyone', 'condition_logic' => 'any']);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testProcessClearsTheAudienceSizeAndMembershipTimestampsSoTheNextRecountIsNotSkippedAsFresh(): void
    {
        $processor = $this->makeProcessor();

        $cleared = [];
        $segment = $this->createMock(Segment::class);
        $segment->method('getEntityId')->willReturn(1);
        $segment->expects(self::exactly(2))->method('setData')->willReturnCallback(
            function (string $key, $value) use (&$cleared, $segment): Segment {
                $cleared[$key] = $value;

                return $segment;
            }
        );
        $this->segmentFactory->method('create')->willReturn($segment);

        $this->segmentConditionCollectionFactory->method('create')->willReturn($this->emptyConditionCollection());

        $processor->process(['name' => 'Edited']);

        self::assertSame(['audience_size_computed_at' => null, 'members_computed_at' => null], $cleared);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testProcessSetsCustomerFacingWhenPosted(): void
    {
        $processor = $this->makeProcessor();

        $segment = $this->createMock(Segment::class);
        $segment->method('getEntityId')->willReturn(1);
        $segment->expects(self::once())->method('setCustomerFacing')->with(true);
        $this->segmentFactory->method('create')->willReturn($segment);

        $this->segmentConditionCollectionFactory->method('create')->willReturn($this->emptyConditionCollection());

        $processor->process(['name' => 'VIP', 'customer_facing' => '1']);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testProcessDefaultsCustomerFacingToFalseWhenNotPosted(): void
    {
        $processor = $this->makeProcessor();

        $segment = $this->createMock(Segment::class);
        $segment->method('getEntityId')->willReturn(1);
        $segment->expects(self::once())->method('setCustomerFacing')->with(false);
        $this->segmentFactory->method('create')->willReturn($segment);

        $this->segmentConditionCollectionFactory->method('create')->willReturn($this->emptyConditionCollection());

        $processor->process(['name' => 'Internal cohort']);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testProcessSavesGroupRowAsNestedJson(): void
    {
        $processor = $this->makeProcessor();

        $segment = $this->createMock(Segment::class);
        $segment->method('getEntityId')->willReturn(1);
        $this->segmentFactory->method('create')->willReturn($segment);

        $this->segmentConditionCollectionFactory->method('create')->willReturn($this->emptyConditionCollection());

        $condition = $this->createMock(SegmentCondition::class);
        $condition->expects(self::once())->method('setData')->with(self::callback(
            fn (array $data) => $data['type'] === 'group'
                && json_decode($data['params'], true) === [
                    'logic' => 'any',
                    'conditions' => [
                        ['type' => 'tag', 'params' => ['tag' => 'vip']],
                        ['type' => 'monetary_total_at_least', 'params' => ['amount' => '1']],
                    ],
                ]
        ));
        $this->segmentConditionFactory->method('create')->willReturn($condition);

        $processor->process([
            'conditions' => ['conditions' => [[
                'type' => 'group',
                'group_logic' => 'any',
                'group_conditions_json' => json_encode([
                    ['type' => 'tag', 'params' => ['tag' => 'vip']],
                    ['type' => 'monetary_total_at_least', 'params' => ['amount' => '1']],
                ]),
            ]]],
        ]);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testProcessSavesAGroupNestedInsideAGroupArbitrarilyDeep(): void
    {
        // Nesting used to be documented as "one level only" (a UI/save-processor limitation, not
        // a GroupWalker one - see Model\Condition\GroupWalker, already arbitrarily deep) -
        // buildGroupConditions() now recurses, so a 'group' item posted inside another group's
        // own group_conditions_json must persist as a real nested {logic, conditions} structure
        // instead of being flattened or dropped as an unrecognized leaf type.
        $processor = $this->makeProcessor();

        $segment = $this->createMock(Segment::class);
        $segment->method('getEntityId')->willReturn(1);
        $this->segmentFactory->method('create')->willReturn($segment);

        $this->segmentConditionCollectionFactory->method('create')->willReturn($this->emptyConditionCollection());

        $condition = $this->createMock(SegmentCondition::class);
        $condition->expects(self::once())->method('setData')->with(self::callback(
            fn (array $data) => $data['type'] === 'group'
                && json_decode($data['params'], true) === [
                    'logic' => 'all',
                    'conditions' => [
                        ['type' => 'tag', 'params' => ['tag' => 'vip']],
                        ['type' => 'group', 'params' => [
                            'logic' => 'any',
                            'conditions' => [
                                ['type' => 'monetary_total_at_least', 'params' => ['amount' => '1']],
                            ],
                        ]],
                    ],
                ]
        ));
        $this->segmentConditionFactory->method('create')->willReturn($condition);

        $processor->process([
            'conditions' => ['conditions' => [[
                'type' => 'group',
                'group_logic' => 'all',
                'group_conditions_json' => json_encode([
                    ['type' => 'tag', 'params' => ['tag' => 'vip']],
                    [
                        'type' => 'group',
                        'group_logic' => 'any',
                        'group_conditions_json' => json_encode([
                            ['type' => 'monetary_total_at_least', 'params' => ['amount' => '1']],
                        ]),
                    ],
                ]),
            ]]],
        ]);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testProcessSkipsNestedGroupRowsWithoutType(): void
    {
        $processor = $this->makeProcessor();

        $segment = $this->createMock(Segment::class);
        $segment->method('getEntityId')->willReturn(1);
        $this->segmentFactory->method('create')->willReturn($segment);

        $this->segmentConditionCollectionFactory->method('create')->willReturn($this->emptyConditionCollection());

        $condition = $this->createMock(SegmentCondition::class);
        $condition->expects(self::once())->method('setData')->with(self::callback(
            fn (array $data) => json_decode($data['params'], true) === ['logic' => 'all', 'conditions' => []]
        ));
        $this->segmentConditionFactory->method('create')->willReturn($condition);

        $processor->process([
            'conditions' => ['conditions' => [[
                'type' => 'group',
                'group_conditions_json' => json_encode([['type' => '']]),
            ]]],
        ]);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testProcessCapsConditionsAtMaxPerList(): void
    {
        $processor = $this->makeProcessor();

        $segment = $this->createMock(Segment::class);
        $segment->method('getEntityId')->willReturn(1);
        $this->segmentFactory->method('create')->willReturn($segment);

        $this->segmentConditionCollectionFactory->method('create')->willReturn($this->emptyConditionCollection());

        $this->segmentConditionFactory->expects(self::exactly(10))->method('create')
            ->willReturn($this->createStub(SegmentCondition::class));

        $rows = [];
        for ($i = 0; $i < 15; $i++) {
            $rows[] = ['type' => 'tag', 'tag' => "tag{$i}"];
        }

        $processor->process(['conditions' => ['conditions' => $rows]]);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testProcessPropagatesExceptionFromSave(): void
    {
        $processor = $this->makeProcessor();

        $segment = $this->createStub(Segment::class);
        $this->segmentFactory->method('create')->willReturn($segment);
        $this->segmentResource->method('save')->willThrowException(new \RuntimeException('db down'));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('db down');

        $processor->process(['entity_id' => 3, 'name' => 'VIP customers']);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testProcessSavesPostedWebsiteIdsDeduplicatingAndSkippingInvalidValues(): void
    {
        $processor = $this->makeProcessor();

        $segment = $this->createStub(Segment::class);
        $segment->method('getEntityId')->willReturn(7);
        $this->segmentFactory->method('create')->willReturn($segment);

        $this->segmentConditionCollectionFactory->method('create')->willReturn($this->emptyConditionCollection());

        $savedWebsiteIds = [];
        $this->segmentWebsiteFactory->method('create')->willReturnCallback(function () use (&$savedWebsiteIds) {
            $website = $this->createMock(SegmentWebsite::class);
            $website->method('setData')->willReturnCallback(function (array $data) use ($website, &$savedWebsiteIds) {
                self::assertSame(7, $data['segment_id']);
                $savedWebsiteIds[] = $data['website_id'];
                return $website;
            });
            return $website;
        });
        $this->segmentWebsiteResource->expects(self::exactly(2))->method('save');

        $processor->process([
            'entity_id' => 7,
            'website_ids' => [1, 2, '2', 0, -1],
        ]);

        self::assertSame([1, 2], $savedWebsiteIds);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testProcessDeletesExistingWebsiteRowsWhenNoneArePosted(): void
    {
        $segment = $this->createStub(Segment::class);
        $segment->method('getEntityId')->willReturn(7);
        $this->segmentFactory->method('create')->willReturn($segment);

        $this->segmentConditionCollectionFactory->method('create')->willReturn($this->emptyConditionCollection());

        $existingWebsite = $this->createMock(SegmentWebsite::class);
        $this->segmentWebsiteCollectionFactory = $this->createStub(SegmentWebsiteCollectionFactory::class);
        $this->segmentWebsiteCollectionFactory->method('create')
            ->willReturn($this->makeWebsiteCollection([$existingWebsite]));

        $this->segmentWebsiteResource->expects(self::once())->method('delete')->with($existingWebsite);
        $this->segmentWebsiteFactory->expects(self::never())->method('create');

        // makeProcessor() must come after reassigning segmentWebsiteCollectionFactory above -
        // the constructor captures that property's value at call time, and a second
        // ->method('create') on the same double never overrides setUp()'s first one.
        $processor = $this->makeProcessor();

        $processor->process(['entity_id' => 7]);
    }
}
