<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model;

use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Framework\App\CacheInterface;
use Magento\Framework\Serialize\Serializer\Json as JsonSerializer;
use Ordo\Automation\Api\Campaign\ActionInterface;
use Ordo\Automation\Api\Campaign\ConditionInterface;
use Ordo\Automation\Model\Campaign\ActionPool;
use Ordo\Automation\Model\Campaign\CampaignEntryGuard;
use Ordo\Automation\Model\Campaign\ConditionPool;
use Ordo\Automation\Model\Campaign\HoldoutSelector;
use Ordo\Automation\Model\Campaign\MessageSendRetryQueue;
use Ordo\Automation\Model\Campaign\SplitVariantSelector;
use Ordo\Automation\Model\CampaignAction;
use Ordo\Automation\Model\CampaignActionFactory;
use Ordo\Automation\Model\CampaignCondition;
use Ordo\Automation\Model\CampaignDispatcher;
use Ordo\Automation\Model\CampaignOutcomeLogger;
use Ordo\Automation\Model\CampaignScheduledAction;
use Ordo\Automation\Model\CampaignScheduledActionFactory;
use Ordo\Automation\Model\CampaignTrigger;
use Ordo\Automation\Model\CampaignWebsite;
use Ordo\Automation\Model\Condition\BooleanGroupCombineStrategy;
use Ordo\Automation\Model\Condition\ConditionGroupEvaluator;
use Ordo\Automation\Model\Condition\GroupWalker;
use Ordo\Automation\Model\CustomerStoreResolver;
use Ordo\Automation\Model\ResourceModel\Campaign\Action\Collection as ActionCollection;
use Ordo\Automation\Model\ResourceModel\Campaign\Action\CollectionFactory as ActionCollectionFactory;
use Ordo\Automation\Model\ResourceModel\Campaign\Collection as CampaignCollection;
use Ordo\Automation\Model\ResourceModel\Campaign\CollectionFactory as CampaignCollectionFactory;
use Ordo\Automation\Model\ResourceModel\Campaign\Condition\Collection as ConditionCollection;
use Ordo\Automation\Model\ResourceModel\Campaign\Condition\CollectionFactory as ConditionCollectionFactory;
use Ordo\Automation\Model\ResourceModel\Campaign\ScheduledAction as CampaignScheduledActionResource;
use Ordo\Automation\Model\ResourceModel\Campaign\Trigger\Collection as TriggerCollection;
use Ordo\Automation\Model\ResourceModel\Campaign\Trigger\CollectionFactory as TriggerCollectionFactory;
use Ordo\Automation\Model\ResourceModel\Campaign\Website\Collection as WebsiteCollection;
use Ordo\Automation\Model\ResourceModel\Campaign\Website\CollectionFactory as WebsiteCollectionFactory;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class CampaignDispatcherTest extends TestCase
{
    private CampaignCollectionFactory $campaignCollectionFactory;
    private TriggerCollectionFactory $triggerCollectionFactory;
    private ConditionCollectionFactory $conditionCollectionFactory;
    private ActionCollectionFactory $actionCollectionFactory;
    private CampaignActionFactory $campaignActionFactory;
    private CampaignScheduledActionFactory $campaignScheduledActionFactory;
    private CampaignScheduledActionResource $campaignScheduledActionResource;
    private ConditionPool $conditionPool;
    private ActionPool $actionPool;
    private SplitVariantSelector $splitVariantSelector;
    private CampaignEntryGuard&\PHPUnit\Framework\MockObject\MockObject $campaignEntryGuard;
    private CacheInterface $cache;
    private LoggerInterface $logger;
    private WebsiteCollectionFactory $campaignWebsiteCollectionFactory;
    private CustomerRepositoryInterface $customerRepository;
    private CustomerStoreResolver $customerStoreResolver;
    private HoldoutSelector&\PHPUnit\Framework\MockObject\MockObject $holdoutSelector;
    private CampaignOutcomeLogger&\PHPUnit\Framework\MockObject\MockObject $campaignOutcomeLogger;

    protected function setUp(): void
    {
        $this->campaignCollectionFactory = $this->createMock(CampaignCollectionFactory::class);
        $this->triggerCollectionFactory = $this->createMock(TriggerCollectionFactory::class);
        $this->conditionCollectionFactory = $this->createMock(ConditionCollectionFactory::class);
        $this->actionCollectionFactory = $this->createMock(ActionCollectionFactory::class);
        // No campaign in any test below is website-scoped unless a test explicitly overrides
        // this - the common case, and keeps every pre-existing test in this file unaffected.
        $this->campaignWebsiteCollectionFactory = $this->createStub(WebsiteCollectionFactory::class);
        $this->campaignWebsiteCollectionFactory->method('create')->willReturn($this->makeWebsiteCollection([]));
        $this->customerRepository = $this->createStub(CustomerRepositoryInterface::class);
        $this->customerStoreResolver = $this->createStub(CustomerStoreResolver::class);
        $this->campaignActionFactory = $this->createStub(CampaignActionFactory::class);
        $this->campaignActionFactory->method('create')->willReturnCallback(fn () => $this->makeRealCampaignAction());
        $this->campaignScheduledActionFactory = $this->createMock(CampaignScheduledActionFactory::class);
        $this->campaignScheduledActionResource = $this->createMock(CampaignScheduledActionResource::class);
        $this->conditionPool = new ConditionPool();
        $this->actionPool = new ActionPool();
        $this->splitVariantSelector = new SplitVariantSelector();
        $this->campaignEntryGuard = $this->createMock(CampaignEntryGuard::class);
        $this->campaignEntryGuard->method('hasPendingEntry')->willReturn(false);
        $this->cache = $this->createStub(CacheInterface::class);
        $this->cache->method('load')->willReturn(false);
        $this->logger = $this->createMock(LoggerInterface::class);
        // Mocked, not real HoldoutSelector/CampaignOutcomeLogger - the determinism/hashing
        // property of HoldoutSelector itself is covered by its own dedicated unit test
        // (Test/Unit/Model/Campaign/HoldoutSelectorTest.php); every test here that doesn't care
        // about holdout at all relies on holdout_percent defaulting to 0 (see makeCampaign()),
        // which short-circuits runCampaign() before isHeldOut() is ever called.
        $this->holdoutSelector = $this->createMock(HoldoutSelector::class);
        $this->campaignOutcomeLogger = $this->createMock(CampaignOutcomeLogger::class);
    }

    private function makeRealCampaignAction(): CampaignAction
    {
        $resource = $this->createStub(\Magento\Framework\Model\ResourceModel\Db\AbstractDb::class);
        $resource->method('getIdFieldName')->willReturn('entity_id');

        return new CampaignAction(
            $this->createStub(\Magento\Framework\Model\Context::class),
            $this->createStub(\Magento\Framework\Registry::class),
            $resource
        );
    }

    private function makeDispatcher(): CampaignDispatcher
    {
        return new CampaignDispatcher(
            $this->campaignCollectionFactory,
            $this->triggerCollectionFactory,
            $this->conditionCollectionFactory,
            $this->actionCollectionFactory,
            $this->campaignActionFactory,
            $this->campaignScheduledActionFactory,
            $this->campaignScheduledActionResource,
            new ConditionGroupEvaluator(
                $this->conditionPool,
                $this->logger,
                new GroupWalker(),
                new BooleanGroupCombineStrategy()
            ),
            $this->actionPool,
            $this->splitVariantSelector,
            $this->campaignEntryGuard,
            $this->cache,
            new JsonSerializer(),
            $this->logger,
            $this->campaignWebsiteCollectionFactory,
            $this->customerRepository,
            $this->customerStoreResolver,
            $this->holdoutSelector,
            $this->campaignOutcomeLogger
        );
    }

    private function makeTriggerCollection(array $campaignIds): TriggerCollection
    {
        $triggers = [];
        foreach ($campaignIds as $campaignId) {
            $trigger = $this->createStub(CampaignTrigger::class);
            $trigger->method('getCampaignId')->willReturn($campaignId);
            $triggers[] = $trigger;
        }

        $collection = $this->createStub(TriggerCollection::class);
        $collection->method('addTriggerEventFilter');
        $collection->method('getIterator')->willReturn(new \ArrayIterator($triggers));

        return $collection;
    }

    private function makeCampaignCollection(array $campaigns): CampaignCollection
    {
        $collection = $this->createStub(CampaignCollection::class);
        $collection->method('addIdsFilter');
        $collection->method('addEnabledFilter');
        $collection->method('getIterator')->willReturn(new \ArrayIterator($campaigns));
        $collection->method('getFirstItem')->willReturn($campaigns[0] ?? $this->createStub(\Ordo\Automation\Model\Campaign::class));

        return $collection;
    }

    /**
     * @param CampaignCondition[] $rows
     */
    private function makeConditionCollection(array $rows): ConditionCollection
    {
        $collection = $this->createStub(ConditionCollection::class);
        $collection->method('addCampaignIdsFilter')->willReturn($collection);
        $collection->method('getIterator')->willReturn(new \ArrayIterator($rows));

        return $collection;
    }

    /**
     * @param CampaignAction[] $rows
     */
    private function makeActionCollection(array $rows): ActionCollection
    {
        $collection = $this->createStub(ActionCollection::class);
        $collection->method('addCampaignIdsFilter')->willReturn($collection);
        $collection->method('getIterator')->willReturn(new \ArrayIterator($rows));

        return $collection;
    }

    /**
     * @param CampaignWebsite[] $rows
     */
    private function makeWebsiteCollection(array $rows): WebsiteCollection
    {
        $collection = $this->createStub(WebsiteCollection::class);
        $collection->method('addCampaignIdsFilter')->willReturn($collection);
        $collection->method('getIterator')->willReturn(new \ArrayIterator($rows));

        return $collection;
    }

    private function makeCampaignWebsiteRow(int $campaignId, int $websiteId): CampaignWebsite
    {
        $row = $this->createStub(CampaignWebsite::class);
        $row->method('getCampaignId')->willReturn($campaignId);
        $row->method('getWebsiteId')->willReturn($websiteId);

        return $row;
    }

    private function makeCampaign(
        int $id,
        string $conditionLogic = 'all',
        int $holdoutPercent = 0,
        ?string $exitConditions = null
    ): \Ordo\Automation\Model\Campaign {
        $campaign = $this->createStub(\Ordo\Automation\Model\Campaign::class);
        $campaign->method('getId')->willReturn($id);
        // CampaignDispatcher reads holdout_percent via getData(), not the typed
        // getHoldoutPercent() accessor - see its own comment on why (PHPStan can't narrow a
        // collection's getFirstItem() result past DataObject, so a typed accessor call resolves
        // as mixed there). Every pre-existing test here relies on this defaulting to 0 (holdout
        // off) - see CampaignDispatcher::runCampaign()'s own "$holdoutPercent <= 0 ... skips the
        // check entirely" docblock - so none of them needed updating for this column to exist.
        $campaign->method('getData')->willReturnMap([
            ['condition_logic', $conditionLogic],
            ['holdout_percent', $holdoutPercent],
            ['exit_conditions', $exitConditions],
        ]);
        return $campaign;
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testDispatchRunsActionWhenNoConditions(): void
    {
        $this->triggerCollectionFactory->method('create')->willReturn($this->makeTriggerCollection([1]));
        $this->campaignCollectionFactory->method('create')->willReturn($this->makeCampaignCollection([$this->makeCampaign(1)]));
        $this->conditionCollectionFactory->method('create')->willReturn($this->makeConditionCollection([]));

        $actionRow = $this->createMock(CampaignAction::class);
        $actionRow->method('getCampaignId')->willReturn(1);
        $actionRow->method('getData')->willReturnMap([['type', 'tag_customer']]);
        $actionRow->method('getParams')->willReturn(['tag' => 'vip']);
        $this->actionCollectionFactory->method('create')->willReturn($this->makeActionCollection([$actionRow]));

        $action = $this->createMock(ActionInterface::class);
        $action->expects(self::once())->method('execute')->with(self::anything(), ['tag' => 'vip']);
        $this->actionPool = new ActionPool(['tag_customer' => $action]);

        $this->makeDispatcher()->dispatch('order_placed', ['customer_id' => 1]);
    }

    /**
     * @param CampaignWebsite[] $rows
     */
    private function stubCampaignWebsites(array $rows): void
    {
        // A fresh stub, not a second ->method('create') on the one from setUp() - PHPUnit
        // matches configured behaviors in configuration order for an unlimited (any()) matcher,
        // so a second willReturn() on the same double never overrides the first.
        $this->campaignWebsiteCollectionFactory = $this->createStub(WebsiteCollectionFactory::class);
        $this->campaignWebsiteCollectionFactory->method('create')->willReturn($this->makeWebsiteCollection($rows));
    }

    private function stubCustomerWebsite(int $customerId, ?int $websiteId): void
    {
        $customer = $this->createStub(CustomerInterface::class);
        $this->customerRepository = $this->createMock(CustomerRepositoryInterface::class);
        $this->customerRepository->expects(self::once())->method('getById')->with($customerId)->willReturn($customer);
        $this->customerStoreResolver = $this->createMock(CustomerStoreResolver::class);
        $this->customerStoreResolver->expects(self::once())->method('resolveWebsiteId')->with($customer)
            ->willReturn($websiteId);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testDispatchRunsAWebsiteScopedCampaignWhenTheCustomersWebsiteMatches(): void
    {
        $this->triggerCollectionFactory->method('create')->willReturn($this->makeTriggerCollection([1]));
        $this->campaignCollectionFactory->method('create')->willReturn($this->makeCampaignCollection([$this->makeCampaign(1)]));
        $this->conditionCollectionFactory->method('create')->willReturn($this->makeConditionCollection([]));
        $this->stubCampaignWebsites([$this->makeCampaignWebsiteRow(1, 5)]);
        $this->stubCustomerWebsite(1, 5);

        $actionRow = $this->createMock(CampaignAction::class);
        $actionRow->method('getCampaignId')->willReturn(1);
        $actionRow->method('getData')->willReturnMap([['type', 'tag_customer']]);
        $actionRow->method('getParams')->willReturn(['tag' => 'vip']);
        $this->actionCollectionFactory->method('create')->willReturn($this->makeActionCollection([$actionRow]));

        $action = $this->createMock(ActionInterface::class);
        $action->expects(self::once())->method('execute');
        $this->actionPool = new ActionPool(['tag_customer' => $action]);

        $this->makeDispatcher()->dispatch('order_placed', ['customer_id' => 1]);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testDispatchSkipsAWebsiteScopedCampaignWhenTheCustomerIsOnADifferentWebsite(): void
    {
        $this->triggerCollectionFactory->method('create')->willReturn($this->makeTriggerCollection([1]));
        $this->campaignCollectionFactory->method('create')->willReturn($this->makeCampaignCollection([$this->makeCampaign(1)]));
        $this->stubCampaignWebsites([$this->makeCampaignWebsiteRow(1, 5)]);
        $this->stubCustomerWebsite(1, 7);

        $action = $this->createMock(ActionInterface::class);
        $action->expects(self::never())->method('execute');
        $this->actionPool = new ActionPool(['tag_customer' => $action]);

        $this->makeDispatcher()->dispatch('order_placed', ['customer_id' => 1]);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testDispatchSkipsAWebsiteScopedCampaignWhenTheCustomersWebsiteCannotBeResolved(): void
    {
        // Fails closed, same philosophy as an unknown condition/action type - can't verify the
        // scope condition, so this campaign doesn't run, rather than running for everyone.
        $this->triggerCollectionFactory->method('create')->willReturn($this->makeTriggerCollection([1]));
        $this->campaignCollectionFactory->method('create')->willReturn($this->makeCampaignCollection([$this->makeCampaign(1)]));
        $this->stubCampaignWebsites([$this->makeCampaignWebsiteRow(1, 5)]);
        $this->customerRepository = $this->createStub(CustomerRepositoryInterface::class);
        $this->customerRepository->method('getById')->willThrowException(
            new \Magento\Framework\Exception\NoSuchEntityException(__('no such customer'))
        );

        $action = $this->createMock(ActionInterface::class);
        $action->expects(self::never())->method('execute');
        $this->actionPool = new ActionPool(['tag_customer' => $action]);

        $this->makeDispatcher()->dispatch('order_placed', ['customer_id' => 1]);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testDispatchSkipsAWebsiteScopedCampaignWhenTheContextHasNoCustomerIdAtAll(): void
    {
        // Same fail-closed philosophy as the "cannot be resolved" case above, for a trigger whose
        // context never carries a customer_id in the first place (e.g. a visitor-only trigger) -
        // customerWebsiteIdFromContext() must short-circuit before ever calling the customer
        // repository, not treat a missing identity as "every website".
        $this->triggerCollectionFactory->method('create')->willReturn($this->makeTriggerCollection([1]));
        $this->campaignCollectionFactory->method('create')->willReturn($this->makeCampaignCollection([$this->makeCampaign(1)]));
        $this->stubCampaignWebsites([$this->makeCampaignWebsiteRow(1, 5)]);
        $this->customerRepository = $this->createMock(CustomerRepositoryInterface::class);
        $this->customerRepository->expects(self::never())->method('getById');

        $action = $this->createMock(ActionInterface::class);
        $action->expects(self::never())->method('execute');
        $this->actionPool = new ActionPool(['tag_customer' => $action]);

        $this->makeDispatcher()->dispatch('visitor_tag_added', ['visitor_id' => 'v1']);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testDispatchRunsSplitActionRunningOnlyTheChosenVariantsActions(): void
    {
        $this->triggerCollectionFactory->method('create')->willReturn($this->makeTriggerCollection([1]));
        $this->campaignCollectionFactory->method('create')->willReturn($this->makeCampaignCollection([$this->makeCampaign(1)]));
        $this->conditionCollectionFactory->method('create')->willReturn($this->makeConditionCollection([]));

        $splitAction = $this->createMock(CampaignAction::class);
        $splitAction->method('getCampaignId')->willReturn(1);
        $splitAction->method('getEntityId')->willReturn(20);
        $splitAction->method('getDelayMinutes')->willReturn(0);
        $splitAction->method('getData')->willReturnMap([['type', 'split']]);
        // Weight 100/0 - deterministically always variant 'a', regardless of identity hash.
        $splitAction->method('getParams')->willReturn([
            'variants' => [
                ['key' => 'a', 'weight' => 100, 'actions' => [['type' => 'tag_customer', 'params' => ['tag' => 'variant-a']]]],
                ['key' => 'b', 'weight' => 0, 'actions' => [['type' => 'tag_customer', 'params' => ['tag' => 'variant-b']]]],
            ],
        ]);
        $this->actionCollectionFactory->method('create')->willReturn($this->makeActionCollection([$splitAction]));

        $action = $this->createMock(ActionInterface::class);
        $action->expects(self::once())->method('execute')
            ->with(self::anything(), ['tag' => 'variant-a']);
        $this->actionPool = new ActionPool(['tag_customer' => $action]);

        $this->makeDispatcher()->dispatch('order_placed', ['customer_id' => 1]);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testDispatchSplitActionStampsChosenVariantIntoContext(): void
    {
        $this->triggerCollectionFactory->method('create')->willReturn($this->makeTriggerCollection([1]));
        $this->campaignCollectionFactory->method('create')->willReturn($this->makeCampaignCollection([$this->makeCampaign(1)]));
        $this->conditionCollectionFactory->method('create')->willReturn($this->makeConditionCollection([]));

        $splitAction = $this->createMock(CampaignAction::class);
        $splitAction->method('getCampaignId')->willReturn(1);
        $splitAction->method('getEntityId')->willReturn(20);
        $splitAction->method('getDelayMinutes')->willReturn(0);
        $splitAction->method('getData')->willReturnMap([['type', 'split']]);
        $splitAction->method('getParams')->willReturn([
            'variants' => [
                ['key' => 'a', 'weight' => 100, 'actions' => [['type' => 'tag_customer', 'params' => []]]],
            ],
        ]);
        $this->actionCollectionFactory->method('create')->willReturn($this->makeActionCollection([$splitAction]));

        $action = $this->createMock(ActionInterface::class);
        $action->expects(self::once())->method('execute')
            ->with(self::callback(fn (array $context): bool => $context['ordo_split_variant'] === 'a'), []);
        $this->actionPool = new ActionPool(['tag_customer' => $action]);

        $this->makeDispatcher()->dispatch('order_placed', ['customer_id' => 1]);
    }

    /**
     * A hand-written variant action spec's "params" isn't guaranteed to be string-keyed (or even
     * an array at all) the way a real CampaignAction row's own getParams() already is - must be
     * normalized to an empty array rather than crashing json_encode()/the executed action.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testDispatchSplitActionNormalizesANonArrayParamsBlobInTheChosenVariant(): void
    {
        $this->triggerCollectionFactory->method('create')->willReturn($this->makeTriggerCollection([1]));
        $this->campaignCollectionFactory->method('create')->willReturn($this->makeCampaignCollection([$this->makeCampaign(1)]));
        $this->conditionCollectionFactory->method('create')->willReturn($this->makeConditionCollection([]));

        $splitAction = $this->createMock(CampaignAction::class);
        $splitAction->method('getCampaignId')->willReturn(1);
        $splitAction->method('getEntityId')->willReturn(20);
        $splitAction->method('getDelayMinutes')->willReturn(0);
        $splitAction->method('getData')->willReturnMap([['type', 'split']]);
        $splitAction->method('getParams')->willReturn([
            'variants' => [
                ['key' => 'a', 'weight' => 100, 'actions' => [['type' => 'tag_customer', 'params' => 'not-an-array']]],
            ],
        ]);
        $this->actionCollectionFactory->method('create')->willReturn($this->makeActionCollection([$splitAction]));

        $action = $this->createMock(ActionInterface::class);
        $action->expects(self::once())->method('execute')->with(self::anything(), []);
        $this->actionPool = new ActionPool(['tag_customer' => $action]);

        $this->makeDispatcher()->dispatch('order_placed', ['customer_id' => 1]);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testDispatchSplitActionSkipsMalformedActionSpecsInsideTheChosenVariant(): void
    {
        $this->triggerCollectionFactory->method('create')->willReturn($this->makeTriggerCollection([1]));
        $this->campaignCollectionFactory->method('create')->willReturn($this->makeCampaignCollection([$this->makeCampaign(1)]));
        $this->conditionCollectionFactory->method('create')->willReturn($this->makeConditionCollection([]));

        $splitAction = $this->createMock(CampaignAction::class);
        $splitAction->method('getCampaignId')->willReturn(1);
        $splitAction->method('getEntityId')->willReturn(20);
        $splitAction->method('getDelayMinutes')->willReturn(0);
        $splitAction->method('getData')->willReturnMap([['type', 'split']]);
        $splitAction->method('getParams')->willReturn([
            'variants' => [
                ['key' => 'a', 'weight' => 100, 'actions' => [
                    'not-an-array',
                    ['params' => []], // missing 'type'
                    ['type' => 123], // 'type' not a string
                    ['type' => 'tag_customer', 'params' => ['tag' => 'kept']],
                ]],
            ],
        ]);
        $this->actionCollectionFactory->method('create')->willReturn($this->makeActionCollection([$splitAction]));

        $action = $this->createMock(ActionInterface::class);
        $action->expects(self::once())->method('execute')->with(self::anything(), ['tag' => 'kept']);
        $this->actionPool = new ActionPool(['tag_customer' => $action]);

        $this->makeDispatcher()->dispatch('order_placed', ['customer_id' => 1]);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testDispatchSplitActionWithNonArrayVariantsParamLogsAndSkips(): void
    {
        $this->triggerCollectionFactory->method('create')->willReturn($this->makeTriggerCollection([1]));
        $this->campaignCollectionFactory->method('create')->willReturn($this->makeCampaignCollection([$this->makeCampaign(1)]));
        $this->conditionCollectionFactory->method('create')->willReturn($this->makeConditionCollection([]));

        $splitAction = $this->createMock(CampaignAction::class);
        $splitAction->method('getCampaignId')->willReturn(1);
        $splitAction->method('getEntityId')->willReturn(20);
        $splitAction->method('getDelayMinutes')->willReturn(0);
        $splitAction->method('getData')->willReturnMap([['type', 'split']]);
        $splitAction->method('getParams')->willReturn(['variants' => 'not-an-array']);
        $this->actionCollectionFactory->method('create')->willReturn($this->makeActionCollection([$splitAction]));

        $this->logger->expects(self::once())->method('error');

        $this->makeDispatcher()->dispatch('order_placed', ['customer_id' => 1]);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testDispatchSplitActionSkipsMalformedVariantEntries(): void
    {
        $this->triggerCollectionFactory->method('create')->willReturn($this->makeTriggerCollection([1]));
        $this->campaignCollectionFactory->method('create')->willReturn($this->makeCampaignCollection([$this->makeCampaign(1)]));
        $this->conditionCollectionFactory->method('create')->willReturn($this->makeConditionCollection([]));

        $splitAction = $this->createMock(CampaignAction::class);
        $splitAction->method('getCampaignId')->willReturn(1);
        $splitAction->method('getEntityId')->willReturn(20);
        $splitAction->method('getDelayMinutes')->willReturn(0);
        $splitAction->method('getData')->willReturnMap([['type', 'split']]);
        $splitAction->method('getParams')->willReturn([
            'variants' => [
                'not-an-array',
                ['weight' => 100, 'actions' => []], // missing 'key'
                ['key' => '', 'weight' => 100, 'actions' => []], // empty 'key'
                ['key' => 'a', 'weight' => 'not-numeric', 'actions' => []], // non-numeric weight
                ['key' => 'kept', 'weight' => 100, 'actions' => [['type' => 'tag_customer', 'params' => []]]],
            ],
        ]);
        $this->actionCollectionFactory->method('create')->willReturn($this->makeActionCollection([$splitAction]));

        $action = $this->createMock(ActionInterface::class);
        $action->expects(self::once())->method('execute')->with(
            self::callback(fn (array $context): bool => $context['ordo_split_variant'] === 'kept'),
            []
        );
        $this->actionPool = new ActionPool(['tag_customer' => $action]);

        $this->makeDispatcher()->dispatch('order_placed', ['customer_id' => 1]);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testDispatchSplitActionWithNoUsableVariantsLogsAndSkips(): void
    {
        $this->triggerCollectionFactory->method('create')->willReturn($this->makeTriggerCollection([1]));
        $this->campaignCollectionFactory->method('create')->willReturn($this->makeCampaignCollection([$this->makeCampaign(1)]));
        $this->conditionCollectionFactory->method('create')->willReturn($this->makeConditionCollection([]));

        $splitAction = $this->createMock(CampaignAction::class);
        $splitAction->method('getCampaignId')->willReturn(1);
        $splitAction->method('getEntityId')->willReturn(20);
        $splitAction->method('getDelayMinutes')->willReturn(0);
        $splitAction->method('getData')->willReturnMap([['type', 'split']]);
        $splitAction->method('getParams')->willReturn(['variants' => []]);
        $this->actionCollectionFactory->method('create')->willReturn($this->makeActionCollection([$splitAction]));

        $this->logger->expects(self::once())->method('error');

        $this->makeDispatcher()->dispatch('order_placed', ['customer_id' => 1]);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testDispatchSplitFollowedByDelayedActionPersistsVariantIntoScheduledContext(): void
    {
        $this->triggerCollectionFactory->method('create')->willReturn($this->makeTriggerCollection([1]));
        $this->campaignCollectionFactory->method('create')->willReturn($this->makeCampaignCollection([$this->makeCampaign(1)]));
        $this->conditionCollectionFactory->method('create')->willReturn($this->makeConditionCollection([]));

        $splitAction = $this->createMock(CampaignAction::class);
        $splitAction->method('getCampaignId')->willReturn(1);
        $splitAction->method('getEntityId')->willReturn(20);
        $splitAction->method('getDelayMinutes')->willReturn(0);
        $splitAction->method('getData')->willReturnMap([['type', 'split']]);
        $splitAction->method('getParams')->willReturn([
            'variants' => [['key' => 'a', 'weight' => 100, 'actions' => []]],
        ]);

        $delayedAction = $this->createStub(CampaignAction::class);
        $delayedAction->method('getCampaignId')->willReturn(1);
        $delayedAction->method('getEntityId')->willReturn(21);
        $delayedAction->method('getDelayMinutes')->willReturn(60);

        $this->actionCollectionFactory->method('create')
            ->willReturn($this->makeActionCollection([$splitAction, $delayedAction]));

        $scheduled = $this->createMock(CampaignScheduledAction::class);
        $scheduled->method('setCampaignId')->willReturnSelf();
        $scheduled->method('setResumeActionId')->willReturnSelf();
        $scheduled->expects(self::once())->method('setContext')
            ->with(self::callback(fn (array $context): bool => $context['ordo_split_variant'] === 'a'));
        $scheduled->method('setRunAt')->willReturnSelf();
        $this->campaignScheduledActionFactory->method('create')->willReturn($scheduled);

        $this->makeDispatcher()->dispatch('order_placed', ['customer_id' => 1]);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testDispatchInjectsCampaignIdIntoContextBeforeRunningActions(): void
    {
        $this->triggerCollectionFactory->method('create')->willReturn($this->makeTriggerCollection([1]));
        $this->campaignCollectionFactory->method('create')->willReturn($this->makeCampaignCollection([$this->makeCampaign(1)]));
        $this->conditionCollectionFactory->method('create')->willReturn($this->makeConditionCollection([]));

        $actionRow = $this->createMock(CampaignAction::class);
        $actionRow->method('getCampaignId')->willReturn(1);
        $actionRow->method('getData')->willReturnMap([['type', 'tag_customer']]);
        $actionRow->method('getParams')->willReturn([]);
        $this->actionCollectionFactory->method('create')->willReturn($this->makeActionCollection([$actionRow]));

        $action = $this->createMock(ActionInterface::class);
        $action->expects(self::once())->method('execute')
            ->with(self::callback(fn (array $context): bool => $context['campaign_id'] === 1), []);
        $this->actionPool = new ActionPool(['tag_customer' => $action]);

        $this->makeDispatcher()->dispatch('order_placed', ['customer_id' => 1]);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testDispatchReturnsEarlyWhenNoTriggerMatches(): void
    {
        $this->triggerCollectionFactory->method('create')->willReturn($this->makeTriggerCollection([]));

        $this->campaignCollectionFactory->expects(self::never())->method('create');
        $this->conditionCollectionFactory->expects(self::never())->method('create');
        $this->actionCollectionFactory->expects(self::never())->method('create');

        $this->makeDispatcher()->dispatch('order_placed', []);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testDispatchUsesCachedCampaignIdsWithoutRequeryingTriggersOrCampaigns(): void
    {
        $this->cache = $this->createStub(CacheInterface::class);
        // Cached shape is now campaign_id => condition_logic (see
        // CampaignDispatcher::campaignIdsForTrigger()), not a plain list of ids.
        $this->cache->method('load')->willReturn('{"1":"all"}');

        $this->triggerCollectionFactory->expects(self::never())->method('create');
        $this->campaignCollectionFactory->expects(self::never())->method('create');

        $this->conditionCollectionFactory->method('create')->willReturn($this->makeConditionCollection([]));

        $actionRow = $this->createMock(CampaignAction::class);
        $actionRow->method('getCampaignId')->willReturn(1);
        $actionRow->method('getData')->willReturnMap([['type', 'tag_customer']]);
        $actionRow->method('getParams')->willReturn([]);
        $this->actionCollectionFactory->method('create')->willReturn($this->makeActionCollection([$actionRow]));

        $action = $this->createMock(ActionInterface::class);
        $action->expects(self::once())->method('execute');
        $this->actionPool = new ActionPool(['tag_customer' => $action]);

        $this->makeDispatcher()->dispatch('order_placed', []);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testHasCampaignsForTriggerIsTrueWhenTheCachedLookupListsACampaign(): void
    {
        $this->cache = $this->createMock(CacheInterface::class);
        $this->cache->expects(self::once())->method('load')
            ->with(CampaignDispatcher::CACHE_KEY_PREFIX . 'exit_intent')
            ->willReturn('{"3":{"logic":"all","holdout_percent":0}}');
        $this->triggerCollectionFactory->expects(self::never())->method('create');

        self::assertTrue($this->makeDispatcher()->hasCampaignsForTrigger('exit_intent'));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testHasCampaignsForTriggerIsFalseWhenNoEnabledCampaignListens(): void
    {
        $this->cache = $this->createStub(CacheInterface::class);
        $this->cache->method('load')->willReturn('[]');

        self::assertFalse($this->makeDispatcher()->hasCampaignsForTrigger('search_no_results'));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testASegmentTriggerOnlyConcernsCampaignsThatNameTheSegment(): void
    {
        $this->cache = $this->createStub(CacheInterface::class);
        $this->cache->method('load')->willReturn(
            '{"3":{"logic":"all","holdout_percent":0,"segment_ids":["7",8]},"4":{"logic":"all","holdout_percent":0}}'
        );
        $dispatcher = $this->makeDispatcher();

        self::assertTrue($dispatcher->hasCampaignsForTrigger('segment_joined', ['segment_id' => 7]));
        self::assertTrue($dispatcher->hasCampaignsForTrigger('segment_left', ['segment_id' => 8]));
        self::assertFalse($dispatcher->hasCampaignsForTrigger('segment_left', ['segment_id' => 9]));
        self::assertFalse($dispatcher->hasCampaignsForTrigger('segment_joined'));
        self::assertTrue($dispatcher->hasCampaignsForTrigger('order_placed', ['segment_id' => 9]));
    }

    /**
     * Campaign 1 names segment 7, campaign 2 another one, campaign 3 none.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testDispatchRunsOnlyTheCampaignOfTheChangedSegment(): void
    {
        $triggers = [];
        foreach ([1 => ['segment_id' => '7'], 2 => ['segment_id' => '8'], 3 => []] as $campaignId => $params) {
            $trigger = $this->createStub(CampaignTrigger::class);
            $trigger->method('getCampaignId')->willReturn($campaignId);
            $trigger->method('getParams')->willReturn($params);
            $triggers[] = $trigger;
        }
        $triggerCollection = $this->createStub(TriggerCollection::class);
        $triggerCollection->method('getIterator')->willReturn(new \ArrayIterator($triggers));
        $this->triggerCollectionFactory->method('create')->willReturn($triggerCollection);
        $this->campaignCollectionFactory->method('create')->willReturn($this->makeCampaignCollection(
            [$this->makeCampaign(1), $this->makeCampaign(2), $this->makeCampaign(3)]
        ));
        $this->conditionCollectionFactory->method('create')->willReturn($this->makeConditionCollection([]));
        $this->actionCollectionFactory->method('create')->willReturn($this->makeActionCollection(array_map(
            function (int $campaignId): CampaignAction {
                $row = $this->createStub(CampaignAction::class);
                $row->method('getCampaignId')->willReturn($campaignId);
                $row->method('getData')->willReturnMap([['type', 'tag_customer']]);
                $row->method('getParams')->willReturn(['tag' => 'campaign-' . $campaignId]);

                return $row;
            },
            [1, 2, 3]
        )));
        $action = $this->createMock(ActionInterface::class);
        $action->expects(self::once())->method('execute')->with(self::anything(), ['tag' => 'campaign-1']);
        $this->actionPool = new ActionPool(['tag_customer' => $action]);

        $this->makeDispatcher()->dispatch('segment_joined', ['customer_id' => 1, 'segment_id' => 7]);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testDispatchUsesCachedHoldoutPercentFromTheCurrentArrayShapedCacheEntry(): void
    {
        $this->cache = $this->createStub(CacheInterface::class);
        // The array shape campaignIdsForTrigger() itself now writes (not the bare
        // campaign_id => 'all'/'any' string the sibling cache-hit test above still covers for
        // backward compatibility with a pre-holdout cache entry).
        $this->cache->method('load')->willReturn('{"1":{"logic":"any","holdout_percent":50}}');

        $this->triggerCollectionFactory->expects(self::never())->method('create');
        $this->campaignCollectionFactory->expects(self::never())->method('create');

        $this->conditionCollectionFactory->method('create')->willReturn($this->makeConditionCollection([]));
        $this->actionCollectionFactory->method('create')->willReturn($this->makeActionCollection([]));

        $this->holdoutSelector->expects(self::once())->method('isHeldOut')->with(1, 7, 50)->willReturn(false);

        $this->makeDispatcher()->dispatch('order_placed', ['customer_id' => 7]);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testDispatchDeduplicatesCampaignWithMultipleMatchingTriggers(): void
    {
        $this->triggerCollectionFactory->method('create')->willReturn($this->makeTriggerCollection([1, 1]));

        $campaignCollection = $this->createMock(CampaignCollection::class);
        $campaignCollection->expects(self::once())->method('addIdsFilter')->with([1]);
        $campaignCollection->method('addEnabledFilter');
        $campaignCollection->method('getIterator')->willReturn(new \ArrayIterator([$this->makeCampaign(1)]));
        $this->campaignCollectionFactory->method('create')->willReturn($campaignCollection);

        $this->conditionCollectionFactory->method('create')->willReturn($this->makeConditionCollection([]));
        $this->actionCollectionFactory->method('create')->willReturn($this->makeActionCollection([]));

        $this->makeDispatcher()->dispatch('order_placed', []);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testDispatchSkipsCampaignWhenConditionNotSatisfied(): void
    {
        $this->triggerCollectionFactory->method('create')->willReturn($this->makeTriggerCollection([1]));
        $this->campaignCollectionFactory->method('create')->willReturn($this->makeCampaignCollection([$this->makeCampaign(1)]));

        $conditionRow = $this->createMock(CampaignCondition::class);
        $conditionRow->method('getCampaignId')->willReturn(1);
        $conditionRow->method('getData')->willReturnMap([['type', 'has_tag']]);
        $conditionRow->method('getParams')->willReturn([]);
        $this->conditionCollectionFactory->method('create')->willReturn($this->makeConditionCollection([$conditionRow]));

        $condition = $this->createStub(ConditionInterface::class);
        $condition->method('isSatisfied')->willReturn(false);
        $this->conditionPool = new ConditionPool(['has_tag' => $condition]);

        // Actions are still batch-loaded for every matched campaign up front (that's the
        // point of batching), but none of them should ever execute() since the condition fails.
        $action = $this->createMock(ActionInterface::class);
        $action->expects(self::never())->method('execute');
        $this->actionPool = new ActionPool(['tag_customer' => $action]);
        $this->actionCollectionFactory->method('create')->willReturn($this->makeActionCollection([]));

        $this->makeDispatcher()->dispatch('order_placed', []);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testDispatchLogsAndSkipsWhenConditionTypeUnknown(): void
    {
        $this->triggerCollectionFactory->method('create')->willReturn($this->makeTriggerCollection([1]));
        $this->campaignCollectionFactory->method('create')->willReturn($this->makeCampaignCollection([$this->makeCampaign(1)]));

        $conditionRow = $this->createMock(CampaignCondition::class);
        $conditionRow->method('getCampaignId')->willReturn(1);
        $conditionRow->method('getData')->willReturnMap([['type', 'unknown_type']]);
        $this->conditionCollectionFactory->method('create')->willReturn($this->makeConditionCollection([$conditionRow]));
        $this->actionCollectionFactory->method('create')->willReturn($this->makeActionCollection([]));

        $this->logger->expects(self::once())->method('error');

        $this->makeDispatcher()->dispatch('order_placed', []);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testDispatchLogsAndContinuesWhenActionTypeUnknown(): void
    {
        $this->triggerCollectionFactory->method('create')->willReturn($this->makeTriggerCollection([1]));
        $this->campaignCollectionFactory->method('create')->willReturn($this->makeCampaignCollection([$this->makeCampaign(1)]));
        $this->conditionCollectionFactory->method('create')->willReturn($this->makeConditionCollection([]));

        $actionRow = $this->createMock(CampaignAction::class);
        $actionRow->method('getCampaignId')->willReturn(1);
        $actionRow->method('getData')->willReturnMap([['type', 'unknown_action']]);
        $this->actionCollectionFactory->method('create')->willReturn($this->makeActionCollection([$actionRow]));

        $this->logger->expects(self::once())->method('error');

        $this->makeDispatcher()->dispatch('order_placed', []);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testDispatchSchedulesInsteadOfRunningWhenActionHasDelay(): void
    {
        $this->triggerCollectionFactory->method('create')->willReturn($this->makeTriggerCollection([1]));
        $this->campaignCollectionFactory->method('create')->willReturn($this->makeCampaignCollection([$this->makeCampaign(1)]));
        $this->conditionCollectionFactory->method('create')->willReturn($this->makeConditionCollection([]));

        $delayedAction = $this->createStub(CampaignAction::class);
        $delayedAction->method('getCampaignId')->willReturn(1);
        $delayedAction->method('getEntityId')->willReturn(42);
        $delayedAction->method('getDelayMinutes')->willReturn(1440);
        $this->actionCollectionFactory->method('create')->willReturn($this->makeActionCollection([$delayedAction]));

        $action = $this->createMock(ActionInterface::class);
        $action->expects(self::never())->method('execute');
        $this->actionPool = new ActionPool(['tag_customer' => $action]);

        $scheduled = $this->createMock(CampaignScheduledAction::class);
        $scheduled->expects(self::once())->method('setCampaignId')->with(1);
        $scheduled->expects(self::once())->method('setResumeActionId')->with(42);
        $scheduled->expects(self::once())->method('setContext')
            ->with(['customer_id' => 1, 'trigger_event' => 'order_placed', 'campaign_id' => 1]);
        $scheduled->expects(self::once())->method('setRunAt');
        $this->campaignScheduledActionFactory->method('create')->willReturn($scheduled);
        $this->campaignScheduledActionResource->expects(self::once())->method('save')->with($scheduled);

        $this->makeDispatcher()->dispatch('order_placed', ['customer_id' => 1]);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testDispatchRunsNonDelayedActionsThenSchedulesRemainingChain(): void
    {
        $this->triggerCollectionFactory->method('create')->willReturn($this->makeTriggerCollection([1]));
        $this->campaignCollectionFactory->method('create')->willReturn($this->makeCampaignCollection([$this->makeCampaign(1)]));
        $this->conditionCollectionFactory->method('create')->willReturn($this->makeConditionCollection([]));

        $immediateAction = $this->createMock(CampaignAction::class);
        $immediateAction->method('getCampaignId')->willReturn(1);
        $immediateAction->method('getEntityId')->willReturn(10);
        $immediateAction->method('getDelayMinutes')->willReturn(0);
        $immediateAction->method('getData')->willReturnMap([['type', 'tag_customer']]);
        $immediateAction->method('getParams')->willReturn(['tag' => 'vip']);

        $delayedAction = $this->createStub(CampaignAction::class);
        $delayedAction->method('getCampaignId')->willReturn(1);
        $delayedAction->method('getEntityId')->willReturn(11);
        $delayedAction->method('getDelayMinutes')->willReturn(60);

        $this->actionCollectionFactory->method('create')->willReturn(
            $this->makeActionCollection([$immediateAction, $delayedAction])
        );

        $action = $this->createMock(ActionInterface::class);
        $action->expects(self::once())->method('execute')->with(self::anything(), ['tag' => 'vip']);
        $this->actionPool = new ActionPool(['tag_customer' => $action]);

        $scheduled = $this->createMock(CampaignScheduledAction::class);
        $scheduled->expects(self::once())->method('setResumeActionId')->with(11);
        $this->campaignScheduledActionFactory->method('create')->willReturn($scheduled);
        $this->campaignScheduledActionResource->expects(self::once())->method('save')->with($scheduled);

        $this->makeDispatcher()->dispatch('order_placed', ['customer_id' => 1]);
    }

    /**
     * Regression for a full-repo /code-review finding: a DB failure writing the scheduled-action
     * row for a LATER action's own delay used to propagate straight out of dispatch() uncaught -
     * which, via Cron\RunScheduledCampaignActions' own catch block, would enqueue a retry keyed
     * on the ORIGINAL resume point, re-running the earlier action that already ran successfully
     * in this same chain. Must be caught and logged instead, same fail-closed shape a normal
     * action's own thrown exception already gets.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testDispatchLogsAndStopsWithoutPropagatingWhenSchedulingTheRemainingChainFails(): void
    {
        $this->triggerCollectionFactory->method('create')->willReturn($this->makeTriggerCollection([1]));
        $this->campaignCollectionFactory->method('create')->willReturn($this->makeCampaignCollection([$this->makeCampaign(1)]));
        $this->conditionCollectionFactory->method('create')->willReturn($this->makeConditionCollection([]));

        $immediateAction = $this->createMock(CampaignAction::class);
        $immediateAction->method('getCampaignId')->willReturn(1);
        $immediateAction->method('getEntityId')->willReturn(10);
        $immediateAction->method('getDelayMinutes')->willReturn(0);
        $immediateAction->method('getData')->willReturnMap([['type', 'tag_customer']]);
        $immediateAction->method('getParams')->willReturn(['tag' => 'vip']);

        $delayedAction = $this->createStub(CampaignAction::class);
        $delayedAction->method('getCampaignId')->willReturn(1);
        $delayedAction->method('getEntityId')->willReturn(11);
        $delayedAction->method('getDelayMinutes')->willReturn(60);

        $this->actionCollectionFactory->method('create')->willReturn(
            $this->makeActionCollection([$immediateAction, $delayedAction])
        );

        $action = $this->createMock(ActionInterface::class);
        $action->expects(self::once())->method('execute')->with(self::anything(), ['tag' => 'vip']);
        $this->actionPool = new ActionPool(['tag_customer' => $action]);

        $scheduled = $this->createStub(CampaignScheduledAction::class);
        $this->campaignScheduledActionFactory->method('create')->willReturn($scheduled);
        $this->campaignScheduledActionResource->method('save')
            ->willThrowException(new \RuntimeException('db down'));

        $this->logger->expects(self::once())->method('error')->with(
            self::stringContains('campaign #1 failed to schedule the delayed resume of action #11')
        );

        $this->makeDispatcher()->dispatch('order_placed', ['customer_id' => 1]);
    }

    /**
     * Regression for a real double-run bug: QuietHoursGate/SendTimeOptimizationGate defer a send
     * by writing a scheduled-action row and returning from allows() without throwing -
     * ActionInterface::execute() returns void either way, so without an explicit signal the
     * dispatcher had no way to tell "this action deferred itself" apart from "this action ran to
     * completion," and immediately ran the NEXT action in the chain instead of pausing it the way
     * a delay_minutes action does - then double-ran that next action again once the cron resumed
     * the deferred one. The first action's mock simulates exactly what deferActionUntil() does:
     * sets the dispatcher's own DEFERRED_CONTEXT_FLAG on $context.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testDispatchStopsTheChainWhenAnActionDefersItselfInsteadOfRunningTheNextActionImmediately(): void
    {
        $this->triggerCollectionFactory->method('create')->willReturn($this->makeTriggerCollection([1]));
        $this->campaignCollectionFactory->method('create')->willReturn($this->makeCampaignCollection([$this->makeCampaign(1)]));
        $this->conditionCollectionFactory->method('create')->willReturn($this->makeConditionCollection([]));

        $deferringAction = $this->createMock(CampaignAction::class);
        $deferringAction->method('getCampaignId')->willReturn(1);
        $deferringAction->method('getEntityId')->willReturn(10);
        $deferringAction->method('getDelayMinutes')->willReturn(0);
        $deferringAction->method('getData')->willReturnMap([['type', 'send_sms']]);
        $deferringAction->method('getParams')->willReturn([]);

        $nextAction = $this->createMock(CampaignAction::class);
        $nextAction->method('getCampaignId')->willReturn(1);
        $nextAction->method('getEntityId')->willReturn(11);
        $nextAction->method('getDelayMinutes')->willReturn(0);
        $nextAction->method('getData')->willReturnMap([['type', 'tag_customer']]);
        $nextAction->method('getParams')->willReturn([]);

        $this->actionCollectionFactory->method('create')->willReturn(
            $this->makeActionCollection([$deferringAction, $nextAction])
        );

        $sendSms = $this->createMock(ActionInterface::class);
        $sendSms->expects(self::once())->method('execute')->willReturnCallback(
            function (array &$context, array $params): void {
                $context['ordo_action_deferred'] = true;
            }
        );

        $tagCustomer = $this->createMock(ActionInterface::class);
        $tagCustomer->expects(self::never())->method('execute');

        $this->actionPool = new ActionPool(['send_sms' => $sendSms, 'tag_customer' => $tagCustomer]);

        $this->makeDispatcher()->dispatch('order_placed', ['customer_id' => 1]);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testDispatchBatchesConditionsAndActionsAcrossMultipleCampaignsInOneQueryEach(): void
    {
        $this->triggerCollectionFactory->method('create')->willReturn($this->makeTriggerCollection([1, 2]));
        $this->campaignCollectionFactory->method('create')->willReturn(
            $this->makeCampaignCollection([$this->makeCampaign(1), $this->makeCampaign(2)])
        );

        $conditionCollection = $this->createMock(ConditionCollection::class);
        $conditionCollection->expects(self::once())->method('addCampaignIdsFilter')->with([1, 2])->willReturnSelf();
        $conditionCollection->method('getIterator')->willReturn(new \ArrayIterator([]));
        $this->conditionCollectionFactory->expects(self::once())->method('create')->willReturn($conditionCollection);

        $actionOfCampaign1 = $this->createMock(CampaignAction::class);
        $actionOfCampaign1->method('getCampaignId')->willReturn(1);
        $actionOfCampaign1->method('getData')->willReturnMap([['type', 'tag_customer']]);
        $actionOfCampaign1->method('getParams')->willReturn(['tag' => 'one']);

        $actionOfCampaign2 = $this->createMock(CampaignAction::class);
        $actionOfCampaign2->method('getCampaignId')->willReturn(2);
        $actionOfCampaign2->method('getData')->willReturnMap([['type', 'tag_customer']]);
        $actionOfCampaign2->method('getParams')->willReturn(['tag' => 'two']);

        $actionCollection = $this->createMock(ActionCollection::class);
        $actionCollection->expects(self::once())->method('addCampaignIdsFilter')->with([1, 2])->willReturnSelf();
        $actionCollection->method('getIterator')->willReturn(new \ArrayIterator([$actionOfCampaign1, $actionOfCampaign2]));
        // A single query is made for BOTH campaigns' actions, not one query per campaign.
        $this->actionCollectionFactory->expects(self::once())->method('create')->willReturn($actionCollection);

        $action = $this->createMock(ActionInterface::class);
        $action->expects(self::exactly(2))->method('execute');
        $this->actionPool = new ActionPool(['tag_customer' => $action]);

        $this->makeDispatcher()->dispatch('order_placed', []);
    }

    /**
     * Builds the pair of collection mocks resumeScheduledAction() now needs: one for the small
     * "find the resume row's own sort_order" lookup query (campaign_id + entity_id filter,
     * getFirstItem()), one for the main "sort_order >= that" query (addCampaignFilter() +
     * getIterator()) - matching the two campaignActionCollectionFactory->create() calls the
     * method makes, in order.
     *
     * @param CampaignAction[] $mainRows
     */
    private function makeResumeActionCollections(
        ?CampaignAction $resumeRow,
        array $mainRows,
        ?\Ordo\Automation\Model\Campaign $campaign = null
    ): void {
        // resumeScheduledAction() now re-checks the campaign is still enabled before doing
        // anything else - default every resume test to "yes, enabled" so only the one test that
        // cares about this (testResumeScheduledActionDoesNothingWhenCampaignIsDisabled) needs to
        // override it. $campaign lets exit-condition tests swap in a campaign stub whose
        // getData('exit_conditions') returns something other than this default's null.
        $this->campaignCollectionFactory->method('create')->willReturn(
            $this->makeCampaignCollection([$campaign ?? $this->makeCampaign(1)])
        );

        $lookupCollection = $this->createStub(ActionCollection::class);
        $lookupCollection->method('addFieldToFilter')->willReturnSelf();
        $lookupCollection->method('getFirstItem')->willReturn(
            $resumeRow ?? $this->createStub(CampaignAction::class)
        );

        $mainCollection = $this->createStub(ActionCollection::class);
        $mainCollection->method('addCampaignFilter')->willReturnSelf();
        $mainCollection->method('addFieldToFilter')->willReturnSelf();
        $mainCollection->method('getIterator')->willReturn(new \ArrayIterator($mainRows));

        $this->actionCollectionFactory->method('create')
            ->willReturnOnConsecutiveCalls($lookupCollection, $mainCollection);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testResumeScheduledActionRunsFromResumePointOnward(): void
    {
        $resumeAction = $this->createMock(CampaignAction::class);
        $resumeAction->method('getEntityId')->willReturn(11);
        $resumeAction->method('getSortOrder')->willReturn(20);
        $resumeAction->method('getDelayMinutes')->willReturn(0);
        $resumeAction->method('getData')->willReturnMap([['type', 'tag_customer']]);
        $resumeAction->method('getParams')->willReturn(['tag' => 'reactivated']);

        // The main query is now filtered to sort_order >= the resume row's own sort_order, so
        // an action that already ran before the resume point is never even loaded — never mind
        // executed — this time around.
        $this->makeResumeActionCollections($resumeAction, [$resumeAction]);

        $action = $this->createMock(ActionInterface::class);
        $action->expects(self::once())->method('execute')->with(self::anything(), ['tag' => 'reactivated']);
        $this->actionPool = new ActionPool(['tag_customer' => $action]);

        $this->makeDispatcher()->resumeScheduledAction(1, 11, ['customer_id' => 1]);
    }

    /**
     * Regression, resume side of the same double-run bug covered by
     * testDispatchStopsTheChainWhenAnActionDefersItselfInsteadOfRunningTheNextActionImmediately():
     * the just-resumed action runs unconditionally (it's the one whose wait just elapsed), but if
     * it defers AGAIN (e.g. the resumed send still lands inside quiet hours - QuietHoursGate's own
     * docblock documents this as expected under clock skew/config changes), the action after it
     * must not run either, the same as a fresh dispatch().
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testResumeScheduledActionStopsTheChainWhenTheResumedActionDefersAgain(): void
    {
        $resumeAction = $this->createMock(CampaignAction::class);
        $resumeAction->method('getEntityId')->willReturn(11);
        $resumeAction->method('getSortOrder')->willReturn(20);
        $resumeAction->method('getDelayMinutes')->willReturn(0);
        $resumeAction->method('getData')->willReturnMap([['type', 'send_sms']]);
        $resumeAction->method('getParams')->willReturn([]);

        $nextAction = $this->createMock(CampaignAction::class);
        $nextAction->method('getEntityId')->willReturn(12);
        $nextAction->method('getSortOrder')->willReturn(30);
        $nextAction->method('getDelayMinutes')->willReturn(0);
        $nextAction->method('getData')->willReturnMap([['type', 'tag_customer']]);
        $nextAction->method('getParams')->willReturn([]);

        $this->makeResumeActionCollections($resumeAction, [$resumeAction, $nextAction]);

        $sendSms = $this->createMock(ActionInterface::class);
        $sendSms->expects(self::once())->method('execute')->willReturnCallback(
            function (array &$context, array $params): void {
                $context['ordo_action_deferred'] = true;
            }
        );

        $tagCustomer = $this->createMock(ActionInterface::class);
        $tagCustomer->expects(self::never())->method('execute');

        $this->actionPool = new ActionPool(['send_sms' => $sendSms, 'tag_customer' => $tagCustomer]);

        $this->makeDispatcher()->resumeScheduledAction(1, 11, ['customer_id' => 1]);
    }

    /**
     * Regression: a 'split' action with its own delay_minutes defers via scheduleResume() the
     * same as any other action, so the row resumeScheduledAction() unconditionally runs at the
     * resume point can itself be a split row - calling runOneAction() on it directly looked it
     * up in ActionPool (which deliberately has no 'split' entry), found nothing, and silently
     * skipped the branch entirely instead of running either variant.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testResumeScheduledActionRunsASplitActionAtTheResumePoint(): void
    {
        $resumeAction = $this->createMock(CampaignAction::class);
        $resumeAction->method('getEntityId')->willReturn(11);
        $resumeAction->method('getSortOrder')->willReturn(20);
        $resumeAction->method('getDelayMinutes')->willReturn(0);
        $resumeAction->method('getData')->willReturnMap([['type', 'split']]);
        // Weight 100/0 - deterministically always variant 'a', regardless of identity hash.
        $resumeAction->method('getParams')->willReturn([
            'variants' => [
                ['key' => 'a', 'weight' => 100, 'actions' => [['type' => 'tag_customer', 'params' => ['tag' => 'variant-a']]]],
                ['key' => 'b', 'weight' => 0, 'actions' => [['type' => 'tag_customer', 'params' => ['tag' => 'variant-b']]]],
            ],
        ]);

        $this->makeResumeActionCollections($resumeAction, [$resumeAction]);

        $action = $this->createMock(ActionInterface::class);
        $action->expects(self::once())->method('execute')->with(self::anything(), ['tag' => 'variant-a']);
        $this->actionPool = new ActionPool(['tag_customer' => $action]);

        $this->makeDispatcher()->resumeScheduledAction(1, 11, ['customer_id' => 1]);
    }

    /**
     * Regression (ADR 0068): resumeScheduledAction() used to have no exception handling at all
     * around the resumed action - a throw escaped uncaught straight to the cron, which retried
     * from the same resume point and could re-run already-succeeded actions. Now it's caught,
     * logged, and the chain stops - the action after the resumed one must never run.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testResumeScheduledActionStopsChainAndLogsWhenResumedActionThrows(): void
    {
        $resumeAction = $this->createMock(CampaignAction::class);
        $resumeAction->method('getEntityId')->willReturn(11);
        $resumeAction->method('getSortOrder')->willReturn(20);
        $resumeAction->method('getDelayMinutes')->willReturn(0);
        $resumeAction->method('getData')->willReturnMap([['type', 'tag_customer']]);
        $resumeAction->method('getParams')->willReturn([]);

        $nextAction = $this->createMock(CampaignAction::class);
        $nextAction->method('getEntityId')->willReturn(12);
        $nextAction->method('getSortOrder')->willReturn(30);
        $nextAction->method('getDelayMinutes')->willReturn(0);
        $nextAction->method('getData')->willReturnMap([['type', 'tag_customer']]);
        $nextAction->method('getParams')->willReturn([]);

        $this->makeResumeActionCollections($resumeAction, [$resumeAction, $nextAction]);

        $action = $this->createMock(ActionInterface::class);
        $action->expects(self::once())->method('execute')->willThrowException(new \RuntimeException('mailer down'));
        $this->actionPool = new ActionPool(['tag_customer' => $action]);

        $this->logger->expects(self::once())->method('error');

        $this->makeDispatcher()->resumeScheduledAction(1, 11, ['customer_id' => 1]);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testResumeScheduledActionFiltersMainQueryBySortOrderOfResumeRow(): void
    {
        $this->campaignCollectionFactory->method('create')->willReturn(
            $this->makeCampaignCollection([$this->makeCampaign(1)])
        );

        $resumeAction = $this->createMock(CampaignAction::class);
        $resumeAction->method('getEntityId')->willReturn(11);
        $resumeAction->method('getSortOrder')->willReturn(30);
        $resumeAction->method('getDelayMinutes')->willReturn(0);
        $resumeAction->method('getData')->willReturnMap([['type', 'tag_customer']]);
        $resumeAction->method('getParams')->willReturn([]);

        $lookupFilters = [];
        $lookupCollection = $this->createMock(ActionCollection::class);
        $lookupCollection->method('addFieldToFilter')->willReturnCallback(
            function (string $field, $condition) use (&$lookupFilters, $lookupCollection) {
                $lookupFilters[] = [$field, $condition];
                return $lookupCollection;
            }
        );
        $lookupCollection->method('getFirstItem')->willReturn($resumeAction);

        $mainFilters = [];
        $mainCollection = $this->createMock(ActionCollection::class);
        $mainCollection->method('addCampaignFilter')->willReturnSelf();
        $mainCollection->method('addFieldToFilter')->willReturnCallback(
            function (string $field, $condition) use (&$mainFilters, $mainCollection) {
                $mainFilters[] = [$field, $condition];
                return $mainCollection;
            }
        );
        $mainCollection->method('getIterator')->willReturn(new \ArrayIterator([$resumeAction]));

        $this->actionCollectionFactory->method('create')
            ->willReturnOnConsecutiveCalls($lookupCollection, $mainCollection);

        $action = $this->createMock(ActionInterface::class);
        $action->expects(self::once())->method('execute');
        $this->actionPool = new ActionPool(['tag_customer' => $action]);

        $this->makeDispatcher()->resumeScheduledAction(1, 11, []);

        self::assertSame([['campaign_id', ['eq' => 1]], ['entity_id', ['eq' => 11]]], $lookupFilters);
        self::assertSame([['sort_order', ['gteq' => 30]]], $mainFilters);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testResumeScheduledActionInjectsCampaignIdIntoContext(): void
    {
        $resumeAction = $this->createMock(CampaignAction::class);
        $resumeAction->method('getEntityId')->willReturn(11);
        $resumeAction->method('getSortOrder')->willReturn(20);
        $resumeAction->method('getDelayMinutes')->willReturn(0);
        $resumeAction->method('getData')->willReturnMap([['type', 'tag_customer']]);
        $resumeAction->method('getParams')->willReturn([]);

        $this->makeResumeActionCollections($resumeAction, [$resumeAction]);

        $action = $this->createMock(ActionInterface::class);
        $action->expects(self::once())->method('execute')
            ->with(self::callback(fn (array $context): bool => $context['campaign_id'] === 9), []);
        $this->actionPool = new ActionPool(['tag_customer' => $action]);

        $this->makeDispatcher()->resumeScheduledAction(9, 11, ['customer_id' => 1]);
    }

    /**
     * Regression: disabling a campaign is documented as pausing it, but a customer already
     * parked mid-chain on a delay_minutes step used to still get every remaining action run once
     * this cron resumed them - resumeScheduledAction() never re-checked the campaign was still
     * enabled, unlike dispatch()/dispatchScheduledTrigger().
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testResumeScheduledActionDoesNothingWhenCampaignIsDisabled(): void
    {
        $this->campaignCollectionFactory->method('create')->willReturn($this->makeCampaignCollection([]));

        $this->actionCollectionFactory->expects(self::never())->method('create');

        $this->makeDispatcher()->resumeScheduledAction(1, 11, []);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testResumeScheduledActionDoesNothingWhenActionNoLongerExists(): void
    {
        // getFirstItem() on the lookup collection returns a fresh, id-less model - the standard
        // AbstractCollection "nothing matched" result - so getEntityId() === null here.
        $this->makeResumeActionCollections(null, []);

        $this->campaignScheduledActionFactory->expects(self::never())->method('create');

        $this->makeDispatcher()->resumeScheduledAction(1, 999, []);
    }

    /**
     * The resume row itself was found (has an entity id), but the main "sort_order >= that"
     * query it it's own sort_order no longer turns it up - e.g. a concurrent edit between the two
     * queries above changed its sort_order. Must not crash trying to run into a chain it can no
     * longer locate.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testResumeScheduledActionDoesNothingWhenResumeRowMissingFromMainQuery(): void
    {
        $resumeAction = $this->createMock(CampaignAction::class);
        $resumeAction->method('getEntityId')->willReturn(11);
        $resumeAction->method('getSortOrder')->willReturn(20);

        // The main query's own result set doesn't include the resume action - simulating the
        // race the code's own docblock describes.
        $this->makeResumeActionCollections($resumeAction, []);

        $action = $this->createMock(ActionInterface::class);
        $action->expects(self::never())->method('execute');
        $this->actionPool = new ActionPool(['tag_customer' => $action]);

        $this->makeDispatcher()->resumeScheduledAction(1, 11, []);
    }

    /**
     * Two due scheduled-action rows of the same (campaign, resume action) - the shape a delayed
     * broadcast produces thousands of times over - must share one set of lookups when the caller
     * passes one memo across both calls: one campaign-enabled query and one resume-row/action-list
     * query pair, not one per row. Both rows' own actions still run.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testResumeScheduledActionMemoizesPerCampaignLookupsAcrossASharedMemo(): void
    {
        $resumeAction = $this->createMock(CampaignAction::class);
        $resumeAction->method('getEntityId')->willReturn(11);
        $resumeAction->method('getSortOrder')->willReturn(20);
        $resumeAction->method('getDelayMinutes')->willReturn(0);
        $resumeAction->method('getData')->willReturnMap([['type', 'tag_customer']]);
        $resumeAction->method('getParams')->willReturn([]);

        $this->campaignCollectionFactory = $this->createMock(CampaignCollectionFactory::class);
        $this->campaignCollectionFactory->expects(self::once())->method('create')
            ->willReturn($this->makeCampaignCollection([$this->makeCampaign(1)]));

        $lookupCollection = $this->createStub(ActionCollection::class);
        $lookupCollection->method('addFieldToFilter')->willReturnSelf();
        $lookupCollection->method('getFirstItem')->willReturn($resumeAction);

        $mainCollection = $this->createStub(ActionCollection::class);
        $mainCollection->method('addCampaignFilter')->willReturnSelf();
        $mainCollection->method('addFieldToFilter')->willReturnSelf();
        $mainCollection->method('getIterator')->willReturn(new \ArrayIterator([$resumeAction]));

        $this->actionCollectionFactory = $this->createMock(ActionCollectionFactory::class);
        $this->actionCollectionFactory->expects(self::exactly(2))->method('create')
            ->willReturnOnConsecutiveCalls($lookupCollection, $mainCollection);

        $action = $this->createMock(ActionInterface::class);
        $action->expects(self::exactly(2))->method('execute');
        $this->actionPool = new ActionPool(['tag_customer' => $action]);

        $dispatcher = $this->makeDispatcher();
        $lookupMemo = [];
        $dispatcher->resumeScheduledAction(1, 11, ['customer_id' => 1], $lookupMemo);
        $dispatcher->resumeScheduledAction(1, 11, ['customer_id' => 1], $lookupMemo);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testDispatchRunsActionWhenAnyConditionLogicHasOneSatisfiedCondition(): void
    {
        $this->triggerCollectionFactory->method('create')->willReturn($this->makeTriggerCollection([1]));
        $this->campaignCollectionFactory->method('create')->willReturn(
            $this->makeCampaignCollection([$this->makeCampaign(1, 'any')])
        );

        $failingRow = $this->createStub(CampaignCondition::class);
        $failingRow->method('getCampaignId')->willReturn(1);
        $failingRow->method('getData')->willReturnMap([['type', 'fails']]);
        $failingRow->method('getParams')->willReturn([]);

        $passingRow = $this->createStub(CampaignCondition::class);
        $passingRow->method('getCampaignId')->willReturn(1);
        $passingRow->method('getData')->willReturnMap([['type', 'passes']]);
        $passingRow->method('getParams')->willReturn([]);

        $this->conditionCollectionFactory->method('create')
            ->willReturn($this->makeConditionCollection([$failingRow, $passingRow]));

        $failingCondition = $this->createStub(ConditionInterface::class);
        $failingCondition->method('isSatisfied')->willReturn(false);
        $passingCondition = $this->createStub(ConditionInterface::class);
        $passingCondition->method('isSatisfied')->willReturn(true);
        $this->conditionPool = new ConditionPool(['fails' => $failingCondition, 'passes' => $passingCondition]);

        $actionRow = $this->createMock(CampaignAction::class);
        $actionRow->method('getCampaignId')->willReturn(1);
        $actionRow->method('getData')->willReturnMap([['type', 'tag_customer']]);
        $actionRow->method('getParams')->willReturn([]);
        $this->actionCollectionFactory->method('create')->willReturn($this->makeActionCollection([$actionRow]));

        $action = $this->createMock(ActionInterface::class);
        $action->expects(self::once())->method('execute');
        $this->actionPool = new ActionPool(['tag_customer' => $action]);

        $this->makeDispatcher()->dispatch('order_placed', []);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testDispatchSkipsCampaignWhenAnyConditionLogicHasNoConditionsSatisfied(): void
    {
        $this->triggerCollectionFactory->method('create')->willReturn($this->makeTriggerCollection([1]));
        $this->campaignCollectionFactory->method('create')->willReturn(
            $this->makeCampaignCollection([$this->makeCampaign(1, 'any')])
        );

        $conditionRow = $this->createStub(CampaignCondition::class);
        $conditionRow->method('getCampaignId')->willReturn(1);
        $conditionRow->method('getData')->willReturnMap([['type', 'has_tag']]);
        $conditionRow->method('getParams')->willReturn([]);
        $this->conditionCollectionFactory->method('create')->willReturn($this->makeConditionCollection([$conditionRow]));

        $condition = $this->createStub(ConditionInterface::class);
        $condition->method('isSatisfied')->willReturn(false);
        $this->conditionPool = new ConditionPool(['has_tag' => $condition]);

        $action = $this->createMock(ActionInterface::class);
        $action->expects(self::never())->method('execute');
        $this->actionPool = new ActionPool(['tag_customer' => $action]);
        $this->actionCollectionFactory->method('create')->willReturn($this->makeActionCollection([]));

        $this->makeDispatcher()->dispatch('order_placed', []);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testDispatchEvaluatesNestedGroupWithItsOwnLogic(): void
    {
        // Top-level AND: has_tag AND (group, OR: score>=999 OR score>=1) - the group only
        // passes via its own internal OR, not the top-level AND.
        $this->triggerCollectionFactory->method('create')->willReturn($this->makeTriggerCollection([1]));
        $this->campaignCollectionFactory->method('create')->willReturn(
            $this->makeCampaignCollection([$this->makeCampaign(1, 'all')])
        );

        $tagRow = $this->createStub(CampaignCondition::class);
        $tagRow->method('getCampaignId')->willReturn(1);
        $tagRow->method('getData')->willReturnMap([['type', 'has_tag']]);
        $tagRow->method('getParams')->willReturn([]);

        $groupRow = $this->createStub(CampaignCondition::class);
        $groupRow->method('getCampaignId')->willReturn(1);
        $groupRow->method('getData')->willReturnMap([['type', 'group']]);
        $groupRow->method('getParams')->willReturn([
            'logic' => 'any',
            'conditions' => [
                ['type' => 'score_at_least', 'params' => ['threshold' => 999]],
                ['type' => 'score_at_least', 'params' => ['threshold' => 1]],
            ],
        ]);

        $this->conditionCollectionFactory->method('create')
            ->willReturn($this->makeConditionCollection([$tagRow, $groupRow]));

        $tagCondition = $this->createStub(ConditionInterface::class);
        $tagCondition->method('isSatisfied')->willReturn(true);

        $scoreCondition = $this->createMock(ConditionInterface::class);
        $scoreCondition->method('isSatisfied')->willReturnMap([
            [['trigger_event' => 'order_placed'], ['threshold' => 999], false],
            [['trigger_event' => 'order_placed'], ['threshold' => 1], true],
        ]);

        $this->conditionPool = new ConditionPool(['has_tag' => $tagCondition, 'score_at_least' => $scoreCondition]);

        $actionRow = $this->createMock(CampaignAction::class);
        $actionRow->method('getCampaignId')->willReturn(1);
        $actionRow->method('getData')->willReturnMap([['type', 'tag_customer']]);
        $actionRow->method('getParams')->willReturn([]);
        $this->actionCollectionFactory->method('create')->willReturn($this->makeActionCollection([$actionRow]));

        $action = $this->createMock(ActionInterface::class);
        $action->expects(self::once())->method('execute');
        $this->actionPool = new ActionPool(['tag_customer' => $action]);

        $this->makeDispatcher()->dispatch('order_placed', []);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testDispatchTreatsAnEmptyNestedGroupAsUnsatisfied(): void
    {
        // Unlike a campaign with zero top-level conditions (which fires unconditionally), a
        // 'group' row an admin built and left with no conditions inside it fails closed - same
        // as SegmentMatcher::evaluateGroup()'s identical rule.
        $this->triggerCollectionFactory->method('create')->willReturn($this->makeTriggerCollection([1]));
        $this->campaignCollectionFactory->method('create')->willReturn(
            $this->makeCampaignCollection([$this->makeCampaign(1)])
        );

        $groupRow = $this->createStub(CampaignCondition::class);
        $groupRow->method('getCampaignId')->willReturn(1);
        $groupRow->method('getData')->willReturnMap([['type', 'group']]);
        $groupRow->method('getParams')->willReturn(['logic' => 'all', 'conditions' => []]);

        $this->conditionCollectionFactory->method('create')
            ->willReturn($this->makeConditionCollection([$groupRow]));

        $this->actionCollectionFactory->method('create')->willReturn($this->makeActionCollection([]));

        $action = $this->createMock(ActionInterface::class);
        $action->expects(self::never())->method('execute');
        $this->actionPool = new ActionPool(['tag_customer' => $action]);

        $this->makeDispatcher()->dispatch('order_placed', []);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testDispatchSkipsMalformedItemsInsideANestedGroup(): void
    {
        // Every entry in this group's own "conditions" is malformed (a bare string, and an item
        // whose "type" isn't itself a string) - both get filtered out by the same guard a
        // hand-crafted/tampered POST could otherwise smuggle past, leaving zero real specs to
        // evaluate, which fails closed exactly like an empty group does.
        $this->triggerCollectionFactory->method('create')->willReturn($this->makeTriggerCollection([1]));
        $this->campaignCollectionFactory->method('create')->willReturn(
            $this->makeCampaignCollection([$this->makeCampaign(1)])
        );

        $groupRow = $this->createStub(CampaignCondition::class);
        $groupRow->method('getCampaignId')->willReturn(1);
        $groupRow->method('getData')->willReturnMap([['type', 'group']]);
        $groupRow->method('getParams')->willReturn([
            'logic' => 'any',
            'conditions' => ['not-an-array', ['type' => 42]],
        ]);

        $this->conditionCollectionFactory->method('create')
            ->willReturn($this->makeConditionCollection([$groupRow]));

        $this->actionCollectionFactory->method('create')->willReturn($this->makeActionCollection([]));

        $action = $this->createMock(ActionInterface::class);
        $action->expects(self::never())->method('execute');
        $this->actionPool = new ActionPool(['tag_customer' => $action]);

        $this->makeDispatcher()->dispatch('order_placed', []);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testDispatchNormalizesANestedGroupItemsNonArrayParamsToEmpty(): void
    {
        // The group's one real item has a "params" that survived JSON-decoding as a plain
        // string, not the string-keyed map a real CampaignCondition row's own getParams() always
        // is - normalized to [] (same as an entirely missing "params" key) rather than passed
        // through as-is or rejected outright.
        $this->triggerCollectionFactory->method('create')->willReturn($this->makeTriggerCollection([1]));
        $this->campaignCollectionFactory->method('create')->willReturn(
            $this->makeCampaignCollection([$this->makeCampaign(1)])
        );

        $groupRow = $this->createStub(CampaignCondition::class);
        $groupRow->method('getCampaignId')->willReturn(1);
        $groupRow->method('getData')->willReturnMap([['type', 'group']]);
        $groupRow->method('getParams')->willReturn([
            'logic' => 'all',
            'conditions' => [['type' => 'score_at_least', 'params' => 'not-an-array']],
        ]);

        $this->conditionCollectionFactory->method('create')
            ->willReturn($this->makeConditionCollection([$groupRow]));

        $scoreCondition = $this->createMock(ConditionInterface::class);
        $scoreCondition->expects(self::once())->method('isSatisfied')
            ->with(['trigger_event' => 'order_placed'], [])->willReturn(true);
        $this->conditionPool = new ConditionPool(['score_at_least' => $scoreCondition]);

        $actionRow = $this->createMock(CampaignAction::class);
        $actionRow->method('getCampaignId')->willReturn(1);
        $actionRow->method('getData')->willReturnMap([['type', 'tag_customer']]);
        $actionRow->method('getParams')->willReturn([]);
        $this->actionCollectionFactory->method('create')->willReturn($this->makeActionCollection([$actionRow]));

        $action = $this->createMock(ActionInterface::class);
        $action->expects(self::once())->method('execute');
        $this->actionPool = new ActionPool(['tag_customer' => $action]);

        $this->makeDispatcher()->dispatch('order_placed', []);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testDispatchLogsAndAbortsWhenBatchLoadingConditionsThrows(): void
    {
        $this->triggerCollectionFactory->method('create')->willReturn($this->makeTriggerCollection([1]));
        $this->campaignCollectionFactory->method('create')->willReturn($this->makeCampaignCollection([$this->makeCampaign(1)]));

        $this->conditionCollectionFactory->method('create')->willThrowException(new \RuntimeException('db error'));

        $this->logger->expects(self::once())->method('error');

        $this->makeDispatcher()->dispatch('order_placed', []);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testDispatchLogsAndContinuesToNextCampaignWhenAnActionThrows(): void
    {
        $this->triggerCollectionFactory->method('create')->willReturn($this->makeTriggerCollection([1, 2]));
        $this->campaignCollectionFactory->method('create')->willReturn(
            $this->makeCampaignCollection([$this->makeCampaign(1), $this->makeCampaign(2)])
        );
        $this->conditionCollectionFactory->method('create')->willReturn($this->makeConditionCollection([]));

        $actionOfCampaign1 = $this->createMock(CampaignAction::class);
        $actionOfCampaign1->method('getCampaignId')->willReturn(1);
        $actionOfCampaign1->method('getData')->willReturnMap([['type', 'tag_customer']]);
        $actionOfCampaign1->method('getParams')->willReturn([]);

        $actionOfCampaign2 = $this->createMock(CampaignAction::class);
        $actionOfCampaign2->method('getCampaignId')->willReturn(2);
        $actionOfCampaign2->method('getData')->willReturnMap([['type', 'tag_customer']]);
        $actionOfCampaign2->method('getParams')->willReturn([]);

        $this->actionCollectionFactory->method('create')->willReturn(
            $this->makeActionCollection([$actionOfCampaign1, $actionOfCampaign2])
        );

        $action = $this->createMock(ActionInterface::class);
        $action->expects(self::exactly(2))->method('execute')
            ->willReturnCallback(function (): void {
                static $calls = 0;
                $calls++;
                if ($calls === 1) {
                    throw new \RuntimeException('mailer down');
                }
            });
        $this->actionPool = new ActionPool(['tag_customer' => $action]);

        // Campaign 1's action throws and is logged; campaign 2 still runs — one campaign
        // failing must not abort the whole dispatch for every other matched campaign.
        $this->logger->expects(self::once())->method('error');

        $this->makeDispatcher()->dispatch('order_placed', []);
    }

    /**
     * Regression (ADR 0068): a mid-chain action's exception must stop the rest of THIS
     * campaign's own remaining actions - the second action must never run.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testDispatchStopsRemainingActionsInTheSameChainWhenOneThrows(): void
    {
        $this->triggerCollectionFactory->method('create')->willReturn($this->makeTriggerCollection([1]));
        $this->campaignCollectionFactory->method('create')->willReturn($this->makeCampaignCollection([$this->makeCampaign(1)]));
        $this->conditionCollectionFactory->method('create')->willReturn($this->makeConditionCollection([]));

        $firstAction = $this->createMock(CampaignAction::class);
        $firstAction->method('getCampaignId')->willReturn(1);
        $firstAction->method('getEntityId')->willReturn(10);
        $firstAction->method('getDelayMinutes')->willReturn(0);
        $firstAction->method('getData')->willReturnMap([['type', 'tag_customer']]);
        $firstAction->method('getParams')->willReturn([]);

        $secondAction = $this->createMock(CampaignAction::class);
        $secondAction->method('getCampaignId')->willReturn(1);
        $secondAction->method('getEntityId')->willReturn(11);
        $secondAction->method('getDelayMinutes')->willReturn(0);
        $secondAction->method('getData')->willReturnMap([['type', 'tag_customer']]);
        $secondAction->method('getParams')->willReturn([]);

        $this->actionCollectionFactory->method('create')->willReturn(
            $this->makeActionCollection([$firstAction, $secondAction])
        );

        $action = $this->createMock(ActionInterface::class);
        $action->expects(self::once())->method('execute')->willThrowException(new \RuntimeException('mailer down'));
        $this->actionPool = new ActionPool(['tag_customer' => $action]);

        $this->logger->expects(self::once())->method('error');

        $this->makeDispatcher()->dispatch('order_placed', []);
    }

    /**
     * Regression: unlike an action throwing (caught inside runOneActionOrSplitStoppingChainOnFailure,
     * covered above), this exercises dispatch()'s own outer per-campaign catch - the one that
     * guards runCampaign() itself, e.g. a dependency runCampaign() calls directly (here,
     * HoldoutSelector::isHeldOut()) throwing before any action ever runs. One campaign's own
     * failure here must not stop the loop from reaching the next matched campaign.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testDispatchLogsAndContinuesToNextCampaignWhenRunCampaignItselfThrows(): void
    {
        $this->triggerCollectionFactory->method('create')->willReturn($this->makeTriggerCollection([1, 2]));
        $this->campaignCollectionFactory->method('create')->willReturn($this->makeCampaignCollection([
            $this->makeCampaign(1, holdoutPercent: 50),
            $this->makeCampaign(2, holdoutPercent: 0),
        ]));
        $this->conditionCollectionFactory->method('create')->willReturn($this->makeConditionCollection([]));

        $actionOfCampaign2 = $this->createMock(CampaignAction::class);
        $actionOfCampaign2->method('getCampaignId')->willReturn(2);
        $actionOfCampaign2->method('getData')->willReturnMap([['type', 'tag_customer']]);
        $actionOfCampaign2->method('getParams')->willReturn([]);
        $this->actionCollectionFactory->method('create')->willReturn($this->makeActionCollection([$actionOfCampaign2]));

        $action = $this->createMock(ActionInterface::class);
        $action->expects(self::once())->method('execute');
        $this->actionPool = new ActionPool(['tag_customer' => $action]);

        $this->holdoutSelector->method('isHeldOut')->willReturnCallback(
            function (int $campaignId) {
                if ($campaignId === 1) {
                    throw new \RuntimeException('holdout lookup down');
                }
                return false;
            }
        );

        // Campaign 1's own runCampaign() call throws (from isHeldOut(), before any action would
        // ever run) and is logged; campaign 2 still runs its action.
        $this->logger->expects(self::once())->method('error');

        $this->makeDispatcher()->dispatch('order_placed', ['customer_id' => 7]);
    }

    /**
     * @param \Ordo\Automation\Model\Campaign $campaign
     */
    private function makeSingleCampaignCollection($campaign): CampaignCollection
    {
        $collection = $this->createStub(CampaignCollection::class);
        $collection->method('addIdsFilter');
        $collection->method('addEnabledFilter');
        $collection->method('getFirstItem')->willReturn($campaign);

        return $collection;
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testDispatchScheduledTriggerRunsActionsForExactlyThatCampaign(): void
    {
        $this->campaignCollectionFactory->method('create')->willReturn(
            $this->makeSingleCampaignCollection($this->makeCampaign(5))
        );

        $conditionCollection = $this->createStub(ConditionCollection::class);
        $conditionCollection->method('addCampaignFilter');
        $conditionCollection->method('getIterator')->willReturn(new \ArrayIterator([]));
        $this->conditionCollectionFactory->method('create')->willReturn($conditionCollection);

        $actionRow = $this->createMock(CampaignAction::class);
        $actionRow->method('getCampaignId')->willReturn(5);
        $actionRow->method('getData')->willReturnMap([['type', 'tag_customer']]);
        $actionRow->method('getParams')->willReturn(['tag' => 'black-friday']);

        $actionCollection = $this->createStub(ActionCollection::class);
        $actionCollection->method('addCampaignFilter');
        $actionCollection->method('getIterator')->willReturn(new \ArrayIterator([$actionRow]));
        $this->actionCollectionFactory->method('create')->willReturn($actionCollection);

        $action = $this->createMock(ActionInterface::class);
        $action->expects(self::once())->method('execute')->with(self::anything(), ['tag' => 'black-friday']);
        $this->actionPool = new ActionPool(['tag_customer' => $action]);

        $this->triggerCollectionFactory->expects(self::never())->method('create');

        $this->makeDispatcher()->dispatchScheduledTrigger(5, ['now' => '2026-11-28 09:00:00']);
    }

    /**
     * One campaign (#5) with a single tag_customer action, for the website-scope tests below.
     */
    private function stubScheduledCampaignWithOneAction(ActionInterface $action): void
    {
        $this->campaignCollectionFactory->method('create')->willReturn(
            $this->makeSingleCampaignCollection($this->makeCampaign(5))
        );

        $conditionCollection = $this->createStub(ConditionCollection::class);
        $conditionCollection->method('addCampaignIdsFilter')->willReturn($conditionCollection);
        $conditionCollection->method('getIterator')->willReturn(new \ArrayIterator([]));
        $this->conditionCollectionFactory->method('create')->willReturn($conditionCollection);

        $actionRow = $this->createStub(CampaignAction::class);
        $actionRow->method('getCampaignId')->willReturn(5);
        $actionRow->method('getData')->willReturnMap([['type', 'tag_customer']]);
        $actionRow->method('getParams')->willReturn(['tag' => 'win-back']);

        $actionCollection = $this->createStub(ActionCollection::class);
        $actionCollection->method('addCampaignIdsFilter')->willReturn($actionCollection);
        $actionCollection->method('getIterator')->willReturn(new \ArrayIterator([$actionRow]));
        $this->actionCollectionFactory->method('create')->willReturn($actionCollection);

        $this->actionPool = new ActionPool(['tag_customer' => $action]);
    }

    /**
     * customer_inactive/anniversary/segment-blast crons call dispatchScheduledTrigger() with a
     * customer_id - a campaign scoped to another website must not reach that customer.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testDispatchScheduledTriggerSkipsAWebsiteScopedCampaignForACustomerOnAnotherWebsite(): void
    {
        $action = $this->createMock(ActionInterface::class);
        $action->expects(self::never())->method('execute');
        $this->stubScheduledCampaignWithOneAction($action);
        $this->stubCampaignWebsites([$this->makeCampaignWebsiteRow(5, 2)]);
        $this->stubCustomerWebsite(9, 1);

        $this->makeDispatcher()->dispatchScheduledTrigger(5, ['customer_id' => 9, 'trigger_event' => 'customer_inactive']);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testDispatchScheduledTriggerRunsAWebsiteScopedCampaignForACustomerOnThatWebsite(): void
    {
        $action = $this->createMock(ActionInterface::class);
        $action->expects(self::once())->method('execute');
        $this->stubScheduledCampaignWithOneAction($action);
        $this->stubCampaignWebsites([$this->makeCampaignWebsiteRow(5, 2)]);
        $this->stubCustomerWebsite(9, 2);

        $this->makeDispatcher()->dispatchScheduledTrigger(5, ['customer_id' => 9, 'trigger_event' => 'customer_inactive']);
    }

    /**
     * @param array<string, mixed> $context
     */
    #[AllowMockObjectsWithoutExpectations]
    #[DataProvider('ordersWithoutACustomer')]
    public function testAGuestOrderStartsOnlyCampaignsOfItsWebsite(array $context, int $runs): void
    {
        $action = $this->createMock(ActionInterface::class);
        $action->expects(self::exactly($runs))->method('execute');
        $this->stubScheduledCampaignWithOneAction($action);
        $this->triggerCollectionFactory->method('create')->willReturn($this->makeTriggerCollection([5]));
        $this->campaignCollectionFactory = $this->createMock(CampaignCollectionFactory::class);
        $this->campaignCollectionFactory->method('create')
            ->willReturn($this->makeCampaignCollection([$this->makeCampaign(5)]));
        $this->stubCampaignWebsites([$this->makeCampaignWebsiteRow(5, 2)]);

        $this->makeDispatcher()->dispatch('order_placed', $context);
    }

    /**
     * @return array<string, array{array<string, mixed>, int}>
     */
    public static function ordersWithoutACustomer(): array
    {
        return [
            'guest on that website' => [['is_guest' => true, 'website_id' => 2], 1],
            'the same after waiting in a queue' => [['is_guest' => true, 'website_id' => '2'], 1],
            'guest on another website' => [['is_guest' => true, 'website_id' => 1], 0],
            'guest, website unknown' => [['is_guest' => true], 0],
            'not a guest order' => [['website_id' => 2], 0],
        ];
    }

    /**
     * scheduled_at/recurring_schedule have no customer to scope - a website-scoped campaign on one
     * of those still fires (filtering would fail closed and silently never run it).
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testDispatchScheduledTriggerWithNoCustomerIgnoresTheWebsiteScope(): void
    {
        $action = $this->createMock(ActionInterface::class);
        $action->expects(self::once())->method('execute');
        $this->stubScheduledCampaignWithOneAction($action);
        $this->campaignWebsiteCollectionFactory = $this->createMock(WebsiteCollectionFactory::class);
        $this->campaignWebsiteCollectionFactory->expects(self::never())->method('create');

        $this->makeDispatcher()->dispatchScheduledTrigger(5, ['trigger_event' => 'recurring_schedule']);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testDispatchScheduledTriggerDoesNothingWhenCampaignDisabledOrMissing(): void
    {
        $missingCampaign = $this->createStub(\Ordo\Automation\Model\Campaign::class);
        $missingCampaign->method('getId')->willReturn(null);

        $this->campaignCollectionFactory->method('create')->willReturn(
            $this->makeSingleCampaignCollection($missingCampaign)
        );

        $this->conditionCollectionFactory->expects(self::never())->method('create');
        $this->actionCollectionFactory->expects(self::never())->method('create');

        $this->makeDispatcher()->dispatchScheduledTrigger(999, []);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testDispatchScheduledTriggerSkipsActionsWhenConditionNotSatisfied(): void
    {
        $this->campaignCollectionFactory->method('create')->willReturn(
            $this->makeSingleCampaignCollection($this->makeCampaign(5))
        );

        $conditionRow = $this->createMock(CampaignCondition::class);
        $conditionRow->method('getData')->willReturnMap([['type', 'unknown_condition_type']]);
        $conditionRow->method('getParams')->willReturn([]);

        $conditionCollection = $this->createStub(ConditionCollection::class);
        $conditionCollection->method('addCampaignFilter');
        $conditionCollection->method('getIterator')->willReturn(new \ArrayIterator([$conditionRow]));
        $this->conditionCollectionFactory->method('create')->willReturn($conditionCollection);

        $this->actionCollectionFactory->expects(self::never())->method('create');

        $this->makeDispatcher()->dispatchScheduledTrigger(5, []);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testDispatchScheduledTriggerRunsActionsWhenAnyConditionLogicHasOneSatisfiedCondition(): void
    {
        $this->campaignCollectionFactory->method('create')->willReturn(
            $this->makeSingleCampaignCollection($this->makeCampaign(5, 'any'))
        );

        $failingRow = $this->createStub(CampaignCondition::class);
        $failingRow->method('getData')->willReturnMap([['type', 'fails']]);
        $failingRow->method('getParams')->willReturn([]);

        $passingRow = $this->createStub(CampaignCondition::class);
        $passingRow->method('getData')->willReturnMap([['type', 'passes']]);
        $passingRow->method('getParams')->willReturn([]);

        $conditionCollection = $this->createStub(ConditionCollection::class);
        $conditionCollection->method('addCampaignFilter');
        $conditionCollection->method('getIterator')->willReturn(new \ArrayIterator([$failingRow, $passingRow]));
        $this->conditionCollectionFactory->method('create')->willReturn($conditionCollection);

        $failingCondition = $this->createStub(ConditionInterface::class);
        $failingCondition->method('isSatisfied')->willReturn(false);
        $passingCondition = $this->createStub(ConditionInterface::class);
        $passingCondition->method('isSatisfied')->willReturn(true);
        $this->conditionPool = new ConditionPool(['fails' => $failingCondition, 'passes' => $passingCondition]);

        $actionRow = $this->createMock(CampaignAction::class);
        $actionRow->method('getCampaignId')->willReturn(5);
        $actionRow->method('getData')->willReturnMap([['type', 'tag_customer']]);
        $actionRow->method('getParams')->willReturn([]);

        $actionCollection = $this->createStub(ActionCollection::class);
        $actionCollection->method('addCampaignFilter');
        $actionCollection->method('getIterator')->willReturn(new \ArrayIterator([$actionRow]));
        $this->actionCollectionFactory->method('create')->willReturn($actionCollection);

        $action = $this->createMock(ActionInterface::class);
        $action->expects(self::once())->method('execute');
        $this->actionPool = new ActionPool(['tag_customer' => $action]);

        $this->makeDispatcher()->dispatchScheduledTrigger(5, []);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testDispatchScheduledTriggerLogsAndSwallowsWhenLoadingConditionsThrows(): void
    {
        $this->campaignCollectionFactory->method('create')->willReturn(
            $this->makeSingleCampaignCollection($this->makeCampaign(5))
        );

        $this->conditionCollectionFactory->method('create')->willThrowException(new \RuntimeException('db error'));
        $this->actionCollectionFactory->expects(self::never())->method('create');

        $this->logger->expects(self::once())->method('error');

        $this->makeDispatcher()->dispatchScheduledTrigger(5, []);
    }

    /**
     * Regression test for the ROADMAP.md "No campaign entry dedup" gap: dispatch() must not
     * re-enter a campaign the customer is already mid-flow in (waiting on a delay_minutes resume).
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testDispatchSkipsACampaignTheCustomerAlreadyHasAPendingEntryIn(): void
    {
        $this->triggerCollectionFactory->method('create')->willReturn($this->makeTriggerCollection([1]));
        $this->campaignCollectionFactory->method('create')->willReturn($this->makeCampaignCollection([$this->makeCampaign(1)]));
        $this->conditionCollectionFactory->method('create')->willReturn($this->makeConditionCollection([]));
        // Conditions/actions for ALL matched campaigns are still batch-loaded up front
        // (dispatch()'s own N+1 avoidance) before the per-campaign guard check - only the actual
        // per-campaign runActionsFrom() call is what the guard must prevent.
        $this->actionCollectionFactory->method('create')->willReturn($this->makeActionCollection([]));

        $this->campaignEntryGuard = $this->createMock(CampaignEntryGuard::class);
        $this->campaignEntryGuard->expects(self::once())->method('hasPendingEntry')->with(1, 42)->willReturn(true);

        $this->makeDispatcher()->dispatch('order_placed', ['customer_id' => 42]);
    }

    /**
     * A dispatch context with no identified customer at all can't be deduped against anything -
     * the guard must be skipped entirely, not treated as "always blocked" or "always allowed
     * against customer 0".
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testDispatchNeverConsultsTheGuardWhenContextHasNoCustomerId(): void
    {
        $this->triggerCollectionFactory->method('create')->willReturn($this->makeTriggerCollection([1]));
        $this->campaignCollectionFactory->method('create')->willReturn($this->makeCampaignCollection([$this->makeCampaign(1)]));
        $this->conditionCollectionFactory->method('create')->willReturn($this->makeConditionCollection([]));
        $this->actionCollectionFactory->method('create')->willReturn($this->makeActionCollection([]));

        $this->campaignEntryGuard = $this->createMock(CampaignEntryGuard::class);
        $this->campaignEntryGuard->expects(self::never())->method('hasPendingEntry');

        $this->makeDispatcher()->dispatch('order_placed', []);
    }

    /**
     * dispatchScheduledTrigger() (the scheduled_at/recurring_schedule entry path) gets the same
     * guard as dispatch() - both end at runActionsFrom($campaignId, ..., 0, $context).
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testDispatchScheduledTriggerSkipsACampaignTheCustomerAlreadyHasAPendingEntryIn(): void
    {
        $this->campaignCollectionFactory->method('create')->willReturn(
            $this->makeSingleCampaignCollection($this->makeCampaign(5))
        );
        $this->conditionCollectionFactory->expects(self::never())->method('create');

        $this->campaignEntryGuard = $this->createMock(CampaignEntryGuard::class);
        $this->campaignEntryGuard->expects(self::once())->method('hasPendingEntry')->with(5, 42)->willReturn(true);

        $this->makeDispatcher()->dispatchScheduledTrigger(5, ['customer_id' => 42]);
    }

    /**
     * resumeScheduledAction() is deliberately NOT guarded - it's the continuation of an already
     * in-flight chain, not a new entry, so it must run even if (hypothetically) a pending row
     * existed for this customer+campaign.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testResumeScheduledActionNeverConsultsTheGuard(): void
    {
        $actionRow = $this->createMock(CampaignAction::class);
        $actionRow->method('getEntityId')->willReturn(11);
        $actionRow->method('getCampaignId')->willReturn(1);
        $actionRow->method('getSortOrder')->willReturn(10);
        $actionRow->method('getDelayMinutes')->willReturn(0);
        $actionRow->method('getData')->willReturnMap([['type', 'tag_customer']]);
        $actionRow->method('getParams')->willReturn([]);
        $this->makeResumeActionCollections($actionRow, [$actionRow]);

        $action = $this->createMock(ActionInterface::class);
        $action->method('execute');
        $this->actionPool = new ActionPool(['tag_customer' => $action]);

        $this->campaignEntryGuard = $this->createMock(CampaignEntryGuard::class);
        $this->campaignEntryGuard->expects(self::never())->method('hasPendingEntry');

        $this->makeDispatcher()->resumeScheduledAction(1, 11, ['customer_id' => 42]);
    }

    /**
     * The roadmap gap this feature closes: a customer who already reached the campaign's goal
     * (e.g. placed the order a delayed abandoned-cart drip was chasing) between two delayed
     * steps must not get the remaining ones just because delay_minutes elapsed.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testResumeScheduledActionSkipsRemainingActionsWhenExitConditionIsMet(): void
    {
        $resumeAction = $this->createMock(CampaignAction::class);
        $resumeAction->method('getEntityId')->willReturn(11);
        $resumeAction->method('getSortOrder')->willReturn(20);
        $resumeAction->method('getDelayMinutes')->willReturn(0);
        $resumeAction->method('getData')->willReturnMap([['type', 'tag_customer']]);
        $resumeAction->method('getParams')->willReturn([]);

        $exitConditions = json_encode([['type' => 'has_converted', 'params' => []]]);
        $this->makeResumeActionCollections(
            $resumeAction,
            [$resumeAction],
            $this->makeCampaign(1, 'all', exitConditions: $exitConditions)
        );

        $exitCondition = $this->createStub(ConditionInterface::class);
        $exitCondition->method('isSatisfied')->willReturn(true);
        $this->conditionPool = new ConditionPool(['has_converted' => $exitCondition]);

        $action = $this->createMock(ActionInterface::class);
        $action->expects(self::never())->method('execute');
        $this->actionPool = new ActionPool(['tag_customer' => $action]);

        $this->makeDispatcher()->resumeScheduledAction(1, 11, ['customer_id' => 1]);
    }

    /**
     * Same chain, but the exit condition isn't satisfied this time - the resumed action (and
     * everything after it) must still run exactly as if no exit conditions were configured.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testResumeScheduledActionRunsNormallyWhenExitConditionIsNotMet(): void
    {
        $resumeAction = $this->createMock(CampaignAction::class);
        $resumeAction->method('getEntityId')->willReturn(11);
        $resumeAction->method('getSortOrder')->willReturn(20);
        $resumeAction->method('getDelayMinutes')->willReturn(0);
        $resumeAction->method('getData')->willReturnMap([['type', 'tag_customer']]);
        $resumeAction->method('getParams')->willReturn(['tag' => 'reactivated']);

        $exitConditions = json_encode([['type' => 'has_converted', 'params' => []]]);
        $this->makeResumeActionCollections(
            $resumeAction,
            [$resumeAction],
            $this->makeCampaign(1, 'all', exitConditions: $exitConditions)
        );

        $exitCondition = $this->createStub(ConditionInterface::class);
        $exitCondition->method('isSatisfied')->willReturn(false);
        $this->conditionPool = new ConditionPool(['has_converted' => $exitCondition]);

        $action = $this->createMock(ActionInterface::class);
        $action->expects(self::once())->method('execute')->with(self::anything(), ['tag' => 'reactivated']);
        $this->actionPool = new ActionPool(['tag_customer' => $action]);

        $this->makeDispatcher()->resumeScheduledAction(1, 11, ['customer_id' => 1]);
    }

    /**
     * Backward-compatible default: a campaign with no exit_conditions configured at all (every
     * campaign that predates this feature) must behave exactly as before - resumeScheduledAction()
     * never skips anything on its account. makeCampaign()'s own default (null) already covers
     * this in every other resume test in this file; this test makes that coverage explicit.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testResumeScheduledActionRunsNormallyWhenNoExitConditionsAreConfigured(): void
    {
        $resumeAction = $this->createMock(CampaignAction::class);
        $resumeAction->method('getEntityId')->willReturn(11);
        $resumeAction->method('getSortOrder')->willReturn(20);
        $resumeAction->method('getDelayMinutes')->willReturn(0);
        $resumeAction->method('getData')->willReturnMap([['type', 'tag_customer']]);
        $resumeAction->method('getParams')->willReturn(['tag' => 'reactivated']);

        $this->makeResumeActionCollections($resumeAction, [$resumeAction], $this->makeCampaign(1));

        $action = $this->createMock(ActionInterface::class);
        $action->expects(self::once())->method('execute')->with(self::anything(), ['tag' => 'reactivated']);
        $this->actionPool = new ActionPool(['tag_customer' => $action]);

        $this->makeDispatcher()->resumeScheduledAction(1, 11, ['customer_id' => 1]);
    }

    /**
     * Regression test for the ROADMAP.md "No time-zone-aware quiet hours" work: an action's own
     * entity_id is stamped into context as ordo_action_id right before execute() - the one piece
     * of identity a Send* action needs to hand QuietHoursGate for deferral.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testDispatchStampsTheActionsOwnEntityIdIntoContextBeforeExecuting(): void
    {
        $this->triggerCollectionFactory->method('create')->willReturn($this->makeTriggerCollection([1]));
        $this->campaignCollectionFactory->method('create')->willReturn($this->makeCampaignCollection([$this->makeCampaign(1)]));
        $this->conditionCollectionFactory->method('create')->willReturn($this->makeConditionCollection([]));

        $actionRow = $this->createMock(CampaignAction::class);
        $actionRow->method('getCampaignId')->willReturn(1);
        $actionRow->method('getEntityId')->willReturn(77);
        $actionRow->method('getDelayMinutes')->willReturn(0);
        $actionRow->method('getData')->willReturnMap([['type', 'tag_customer']]);
        $actionRow->method('getParams')->willReturn([]);
        $this->actionCollectionFactory->method('create')->willReturn($this->makeActionCollection([$actionRow]));

        $action = $this->createMock(ActionInterface::class);
        $action->expects(self::once())->method('execute')
            ->with(self::callback(fn (array $context): bool => $context['ordo_action_id'] === 77), []);
        $this->actionPool = new ActionPool(['tag_customer' => $action]);

        $this->makeDispatcher()->dispatch('order_placed', ['customer_id' => 1]);
    }

    /**
     * deferActionUntil() (QuietHoursGate's public entry point into the scheduled-action write
     * path) must write the exact same row shape scheduleResume() does, just with an explicit
     * run_at instead of one computed from delay_minutes.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testDeferActionUntilWritesAScheduledActionRowWithTheGivenRunAt(): void
    {
        $scheduled = $this->createMock(CampaignScheduledAction::class);
        $scheduled->expects(self::once())->method('setCampaignId')->with(3);
        $scheduled->expects(self::once())->method('setResumeActionId')->with(15);
        $scheduled->expects(self::once())->method('setContext')->with(['customer_id' => 9]);
        $scheduled->expects(self::once())->method('setRunAt')->with('2026-01-16 08:00:00');
        $this->campaignScheduledActionFactory->method('create')->willReturn($scheduled);
        $this->campaignScheduledActionResource->expects(self::once())->method('save')->with($scheduled);

        $context = ['customer_id' => 9];
        $this->makeDispatcher()->deferActionUntil(3, 15, '2026-01-16 08:00:00', $context);

        self::assertTrue($context['ordo_action_deferred'] ?? false);
    }

    /**
     * A retried send already had the rest of its chain run after the first attempt failed, so
     * a resume from that action would send the later steps twice.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testDeferActionUntilOnlyReportsTheTimeBackDuringARetry(): void
    {
        $this->campaignScheduledActionFactory->expects(self::never())->method('create');
        $this->campaignScheduledActionResource->expects(self::never())->method('save');

        $context = ['customer_id' => 9, MessageSendRetryQueue::RETRY_CONTEXT_FLAG => true];
        $this->makeDispatcher()->deferActionUntil(3, 15, '2026-01-16 08:00:00', $context);

        self::assertSame([
            'customer_id' => 9,
            MessageSendRetryQueue::RETRY_CONTEXT_FLAG => true,
            MessageSendRetryQueue::RETRY_POSTPONED_UNTIL => '2026-01-16 08:00:00',
        ], $context);
    }

    /**
     * ROADMAP.md "No holdout group" (docs/adr/0057): a customer the HoldoutSelector says is held
     * out gets logged once, via CampaignOutcomeLogger::logHeldOut() - and never reaches
     * runActionsFrom() at all.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testDispatchHoldsOutCustomerLoggingInsteadOfRunningAnyAction(): void
    {
        $this->triggerCollectionFactory->method('create')->willReturn($this->makeTriggerCollection([1]));
        $this->campaignCollectionFactory->method('create')->willReturn(
            $this->makeCampaignCollection([$this->makeCampaign(1, 'all', 50)])
        );
        $this->conditionCollectionFactory->method('create')->willReturn($this->makeConditionCollection([]));

        $actionRow = $this->createMock(CampaignAction::class);
        $actionRow->method('getCampaignId')->willReturn(1);
        $actionRow->method('getData')->willReturnMap([['type', 'tag_customer']]);
        $actionRow->method('getParams')->willReturn(['tag' => 'vip']);
        $this->actionCollectionFactory->method('create')->willReturn($this->makeActionCollection([$actionRow]));

        $action = $this->createMock(ActionInterface::class);
        $action->expects(self::never())->method('execute');
        $this->actionPool = new ActionPool(['tag_customer' => $action]);

        $this->holdoutSelector->expects(self::once())->method('isHeldOut')->with(1, 7, 50)->willReturn(true);
        $this->campaignOutcomeLogger->expects(self::once())->method('logHeldOut')->with(1, 7, 100);
        $this->campaignOutcomeLogger->expects(self::never())->method('logSent');

        $this->makeDispatcher()->dispatch('order_placed', ['customer_id' => 7, 'order_id' => 100]);
    }

    /**
     * A positive holdout_percent that HoldoutSelector says this particular customer is NOT in
     * must still run the campaign's actions exactly as if holdout didn't exist.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testDispatchRunsActionsNormallyWhenHoldoutSelectorSaysCustomerIsNotHeldOut(): void
    {
        $this->triggerCollectionFactory->method('create')->willReturn($this->makeTriggerCollection([1]));
        $this->campaignCollectionFactory->method('create')->willReturn(
            $this->makeCampaignCollection([$this->makeCampaign(1, 'all', 50)])
        );
        $this->conditionCollectionFactory->method('create')->willReturn($this->makeConditionCollection([]));

        $actionRow = $this->createMock(CampaignAction::class);
        $actionRow->method('getCampaignId')->willReturn(1);
        $actionRow->method('getData')->willReturnMap([['type', 'tag_customer']]);
        $actionRow->method('getParams')->willReturn(['tag' => 'vip']);
        $this->actionCollectionFactory->method('create')->willReturn($this->makeActionCollection([$actionRow]));

        $action = $this->createMock(ActionInterface::class);
        $action->expects(self::once())->method('execute')->with(self::anything(), ['tag' => 'vip']);
        $this->actionPool = new ActionPool(['tag_customer' => $action]);

        $this->holdoutSelector->method('isHeldOut')->willReturn(false);
        $this->campaignOutcomeLogger->expects(self::never())->method('logHeldOut');

        $this->makeDispatcher()->dispatch('order_placed', ['customer_id' => 7]);
    }

    /**
     * Backward compatibility: holdout_percent unset/0 (every pre-existing campaign, since this is
     * a new nullable column) must never consult HoldoutSelector at all - not "consult it and get
     * false back", genuinely skipped, so a campaign nobody configured this on behaves byte-for-
     * byte as it did before this feature existed.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testDispatchNeverConsultsHoldoutSelectorWhenHoldoutPercentIsZero(): void
    {
        $this->triggerCollectionFactory->method('create')->willReturn($this->makeTriggerCollection([1]));
        $this->campaignCollectionFactory->method('create')->willReturn(
            $this->makeCampaignCollection([$this->makeCampaign(1)])
        );
        $this->conditionCollectionFactory->method('create')->willReturn($this->makeConditionCollection([]));

        $actionRow = $this->createMock(CampaignAction::class);
        $actionRow->method('getCampaignId')->willReturn(1);
        $actionRow->method('getData')->willReturnMap([['type', 'tag_customer']]);
        $actionRow->method('getParams')->willReturn([]);
        $this->actionCollectionFactory->method('create')->willReturn($this->makeActionCollection([$actionRow]));

        $action = $this->createMock(ActionInterface::class);
        $action->expects(self::once())->method('execute');
        $this->actionPool = new ActionPool(['tag_customer' => $action]);

        $this->holdoutSelector->expects(self::never())->method('isHeldOut');
        $this->campaignOutcomeLogger->expects(self::never())->method('logHeldOut');

        $this->makeDispatcher()->dispatch('order_placed', ['customer_id' => 7]);
    }

    /**
     * No stable customer identity in context (e.g. a purely visitor-scoped trigger) - skips the
     * holdout check entirely rather than holding out "as" nobody, same guard shape
     * customerIdFromContext() already gives the entry-guard check above it.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testDispatchSkipsHoldoutCheckWhenContextHasNoCustomerId(): void
    {
        $this->triggerCollectionFactory->method('create')->willReturn($this->makeTriggerCollection([1]));
        $this->campaignCollectionFactory->method('create')->willReturn(
            $this->makeCampaignCollection([$this->makeCampaign(1, 'all', 100)])
        );
        $this->conditionCollectionFactory->method('create')->willReturn($this->makeConditionCollection([]));

        $actionRow = $this->createMock(CampaignAction::class);
        $actionRow->method('getCampaignId')->willReturn(1);
        $actionRow->method('getData')->willReturnMap([['type', 'tag_customer']]);
        $actionRow->method('getParams')->willReturn([]);
        $this->actionCollectionFactory->method('create')->willReturn($this->makeActionCollection([$actionRow]));

        $action = $this->createMock(ActionInterface::class);
        $action->expects(self::once())->method('execute');
        $this->actionPool = new ActionPool(['tag_customer' => $action]);

        $this->holdoutSelector->expects(self::never())->method('isHeldOut');

        $this->makeDispatcher()->dispatch('order_placed', []);
    }

    /**
     * dispatchScheduledTrigger() (the scheduled_at/recurring_schedule entry path) reads
     * holdout_percent straight off the loaded campaign model, not off the cached trigger-lookup
     * payload dispatch() uses - same "both paths end at runCampaign()" sharing as the entry-guard
     * test above this one.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testDispatchScheduledTriggerHoldsOutCustomerLoggingInsteadOfRunningAnyAction(): void
    {
        $this->campaignCollectionFactory->method('create')->willReturn(
            $this->makeSingleCampaignCollection($this->makeCampaign(5, 'all', 100))
        );
        $this->conditionCollectionFactory->method('create')->willReturn($this->makeConditionCollection([]));

        $actionRow = $this->createMock(CampaignAction::class);
        $actionRow->method('getCampaignId')->willReturn(5);
        $actionRow->method('getData')->willReturnMap([['type', 'tag_customer']]);
        $actionRow->method('getParams')->willReturn([]);
        $this->actionCollectionFactory->method('create')->willReturn($this->makeActionCollection([$actionRow]));

        $action = $this->createMock(ActionInterface::class);
        $action->expects(self::never())->method('execute');
        $this->actionPool = new ActionPool(['tag_customer' => $action]);

        $this->holdoutSelector->expects(self::once())->method('isHeldOut')->with(5, 42, 100)->willReturn(true);
        $this->campaignOutcomeLogger->expects(self::once())->method('logHeldOut')->with(5, 42, null);

        $this->makeDispatcher()->dispatchScheduledTrigger(5, ['customer_id' => 42]);
    }

    private function makeTagActionRow(int $campaignId, string $tag, int $entityId = 0, int $sortOrder = 0): CampaignAction
    {
        $row = $this->createStub(CampaignAction::class);
        $row->method('getCampaignId')->willReturn($campaignId);
        $row->method('getEntityId')->willReturn($entityId);
        $row->method('getSortOrder')->willReturn($sortOrder);
        $row->method('getDelayMinutes')->willReturn(0);
        $row->method('getData')->willReturnMap([['type', 'tag_customer']]);
        $row->method('getParams')->willReturn(['tag' => $tag]);

        return $row;
    }

    /**
     * Collects every tag_customer action's 'tag' param in execution order.
     *
     * @param list<string> $executedTags
     */
    private function recordTagActions(array &$executedTags): void
    {
        $action = $this->createStub(ActionInterface::class);
        $action->method('execute')->willReturnCallback(
            function (array &$context, array $params) use (&$executedTags): void {
                $executedTags[] = $params['tag'];
            }
        );
        $this->actionPool = new ActionPool(['tag_customer' => $action]);
    }

    private function makeConditionRow(int $campaignId, string $type): CampaignCondition
    {
        $row = $this->createStub(CampaignCondition::class);
        $row->method('getCampaignId')->willReturn($campaignId);
        $row->method('getData')->willReturnMap([['type', $type]]);
        $row->method('getParams')->willReturn([]);

        return $row;
    }

    /**
     * The uncached lookup must ask for this trigger event's campaigns, only enabled ones, and
     * cache the result under this event's own key and tags - with holdout_percent clamped to
     * 0-100 before it's stored.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testDispatchLooksUpOnlyEnabledCampaignsForTheEventAndCachesThemUnderTheEventsKeyAndTags(): void
    {
        $triggerCollection = $this->createMock(TriggerCollection::class);
        $triggerCollection->expects(self::once())->method('addTriggerEventFilter')->with('order_placed');
        $triggerCollection->method('getIterator')->willReturn(new \ArrayIterator([
            $this->makeTriggerCollection([1])->getIterator()->current(),
            $this->makeTriggerCollection([2])->getIterator()->current(),
        ]));
        $this->triggerCollectionFactory->method('create')->willReturn($triggerCollection);

        $campaignCollection = $this->createMock(CampaignCollection::class);
        $campaignCollection->expects(self::once())->method('addIdsFilter')->with([1, 2]);
        $campaignCollection->expects(self::once())->method('addEnabledFilter');
        $campaignCollection->method('getIterator')->willReturn(new \ArrayIterator([
            $this->makeCampaign(1, 'any', 150),
            $this->makeCampaign(2, 'all', -5),
        ]));
        $this->campaignCollectionFactory->method('create')->willReturn($campaignCollection);

        $this->cache = $this->createMock(CacheInterface::class);
        $this->cache->method('load')->willReturn(false);
        $this->cache->expects(self::once())->method('save')->with(
            '{"1":{"logic":"any","holdout_percent":100,"segment_ids":[]},"2":{"logic":"all","holdout_percent":0,"segment_ids":[]}}',
            'ordo_campaign_trigger_order_placed',
            ['ordo_campaign', 'ordo_campaign_trigger_order_placed']
        );

        $this->conditionCollectionFactory->method('create')->willReturn($this->makeConditionCollection([]));
        $this->actionCollectionFactory->method('create')->willReturn($this->makeActionCollection([]));

        $this->makeDispatcher()->dispatch('order_placed', []);
    }

    /**
     * A cache entry isn't trusted as-is: holdout is clamped, a missing logic/holdout falls back
     * to all/0, and a pre-holdout entry (a bare 'any'/'all' string) still works. Every campaign
     * in the entry runs, not just the first.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testDispatchNormalizesEveryCampaignInACachedEntryBeforeUsingIt(): void
    {
        $this->cache = $this->createStub(CacheInterface::class);
        $this->cache->method('load')->willReturn(
            '{"1":{"logic":"any","holdout_percent":150},"2":{"logic":"bogus"},"3":"any",'
            . '"4":{"logic":"any","holdout_percent":-5},"5":{"logic":"any"}}'
        );

        // Every campaign has one passing and one failing condition: only 'any' campaigns run.
        $conditions = [];
        foreach ([1, 2, 3, 4, 5] as $campaignId) {
            $conditions[] = $this->makeConditionRow($campaignId, 'passes');
            $conditions[] = $this->makeConditionRow($campaignId, 'fails');
        }
        $this->conditionCollectionFactory->method('create')->willReturn($this->makeConditionCollection($conditions));
        $passes = $this->createStub(ConditionInterface::class);
        $passes->method('isSatisfied')->willReturn(true);
        $fails = $this->createStub(ConditionInterface::class);
        $fails->method('isSatisfied')->willReturn(false);
        $this->conditionPool = new ConditionPool(['passes' => $passes, 'fails' => $fails]);

        $this->actionCollectionFactory->method('create')->willReturn($this->makeActionCollection([
            $this->makeTagActionRow(1, 'c1'),
            $this->makeTagActionRow(2, 'c2'),
            $this->makeTagActionRow(3, 'c3'),
            $this->makeTagActionRow(4, 'c4'),
            $this->makeTagActionRow(5, 'c5'),
        ]));
        $executedTags = [];
        $this->recordTagActions($executedTags);

        // Only campaign 1 has a holdout, clamped to 100; a negative or missing one means none.
        $this->holdoutSelector->expects(self::once())->method('isHeldOut')->with(1, 7, 100)->willReturn(false);

        $this->makeDispatcher()->dispatch('order_placed', ['customer_id' => 7]);

        self::assertSame(['c1', 'c3', 'c4', 'c5'], $executedTags);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testDispatchRunsEveryWebsiteScopedCampaignOnTheCustomersWebsite(): void
    {
        $this->triggerCollectionFactory->method('create')->willReturn($this->makeTriggerCollection([1, 2]));
        $this->campaignCollectionFactory->method('create')->willReturn(
            $this->makeCampaignCollection([$this->makeCampaign(1), $this->makeCampaign(2)])
        );
        $this->conditionCollectionFactory->method('create')->willReturn($this->makeConditionCollection([]));

        $websiteCollection = $this->createMock(WebsiteCollection::class);
        $websiteCollection->expects(self::once())->method('addCampaignIdsFilter')->with([1, 2])->willReturnSelf();
        $websiteCollection->method('getIterator')->willReturn(new \ArrayIterator([
            $this->makeCampaignWebsiteRow(1, 5),
            $this->makeCampaignWebsiteRow(2, 5),
        ]));
        $this->campaignWebsiteCollectionFactory = $this->createStub(WebsiteCollectionFactory::class);
        $this->campaignWebsiteCollectionFactory->method('create')->willReturn($websiteCollection);
        $this->stubCustomerWebsite(1, 5);

        $this->actionCollectionFactory->method('create')->willReturn($this->makeActionCollection([
            $this->makeTagActionRow(1, 'c1'),
            $this->makeTagActionRow(2, 'c2'),
        ]));
        $executedTags = [];
        $this->recordTagActions($executedTags);

        $this->makeDispatcher()->dispatch('order_placed', ['customer_id' => 1]);

        self::assertSame(['c1', 'c2'], $executedTags);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testDispatchDoesNotCheckWebsiteScopeWhenNoCampaignListensForTheEvent(): void
    {
        $this->triggerCollectionFactory->method('create')->willReturn($this->makeTriggerCollection([]));
        $this->campaignWebsiteCollectionFactory = $this->createMock(WebsiteCollectionFactory::class);
        $this->campaignWebsiteCollectionFactory->expects(self::never())->method('create');

        $this->makeDispatcher()->dispatch('order_placed', ['customer_id' => 1]);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testDispatchLoadsNoConditionsWhenTheWebsiteScopeRulesOutEveryCampaign(): void
    {
        $this->triggerCollectionFactory->method('create')->willReturn($this->makeTriggerCollection([1]));
        $this->campaignCollectionFactory->method('create')->willReturn($this->makeCampaignCollection([$this->makeCampaign(1)]));
        $this->stubCampaignWebsites([$this->makeCampaignWebsiteRow(1, 5)]);
        $this->stubCustomerWebsite(1, 7);

        $this->conditionCollectionFactory->expects(self::never())->method('create');

        $this->makeDispatcher()->dispatch('order_placed', ['customer_id' => 1]);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testDispatchDoesNotTouchAnyCampaignWhenBatchLoadingConditionsThrows(): void
    {
        $this->triggerCollectionFactory->method('create')->willReturn($this->makeTriggerCollection([1]));
        $this->campaignCollectionFactory->method('create')->willReturn($this->makeCampaignCollection([$this->makeCampaign(1)]));
        $this->conditionCollectionFactory->method('create')->willThrowException(new \RuntimeException('db error'));

        $this->campaignEntryGuard = $this->createMock(CampaignEntryGuard::class);
        $this->campaignEntryGuard->expects(self::never())->method('hasPendingEntry');

        $this->makeDispatcher()->dispatch('order_placed', ['customer_id' => 1]);
    }

    /**
     * Ids and amounts arrive from the database/queue as numeric strings.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testDispatchAcceptsCustomerAndOrderIdsAsNumericStrings(): void
    {
        $this->triggerCollectionFactory->method('create')->willReturn($this->makeTriggerCollection([1]));
        $this->campaignCollectionFactory->method('create')->willReturn(
            $this->makeCampaignCollection([$this->makeCampaign(1, 'all', 50)])
        );
        $this->conditionCollectionFactory->method('create')->willReturn($this->makeConditionCollection([]));
        $this->actionCollectionFactory->method('create')->willReturn($this->makeActionCollection([]));

        $this->holdoutSelector->method('isHeldOut')->willReturn(true);
        $this->campaignOutcomeLogger->expects(self::once())->method('logHeldOut')->with(1, 7, 100);

        $this->makeDispatcher()->dispatch('order_placed', ['customer_id' => '7', 'order_id' => '100']);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testDispatchScheduledTriggerLoadsOnlyThatEnabledCampaignAndItsOwnConditionsAndActions(): void
    {
        $campaignCollection = $this->createMock(CampaignCollection::class);
        $campaignCollection->expects(self::once())->method('addIdsFilter')->with([5]);
        $campaignCollection->expects(self::once())->method('addEnabledFilter');
        $campaignCollection->method('getFirstItem')->willReturn($this->makeCampaign(5, 'all', 150));
        $this->campaignCollectionFactory->method('create')->willReturn($campaignCollection);

        $conditionCollection = $this->createMock(ConditionCollection::class);
        $conditionCollection->expects(self::once())->method('addCampaignFilter')->with(5);
        $conditionCollection->method('getIterator')->willReturn(new \ArrayIterator([]));
        $this->conditionCollectionFactory->method('create')->willReturn($conditionCollection);

        $actionCollection = $this->createMock(ActionCollection::class);
        $actionCollection->expects(self::once())->method('addCampaignFilter')->with(5);
        $actionCollection->method('getIterator')->willReturn(new \ArrayIterator([$this->makeTagActionRow(5, 'c5')]));
        $this->actionCollectionFactory->method('create')->willReturn($actionCollection);

        $executedTags = [];
        $this->recordTagActions($executedTags);
        // holdout_percent 150 is clamped to 100.
        $this->holdoutSelector->expects(self::once())->method('isHeldOut')->with(5, 42, 100)->willReturn(false);

        $this->makeDispatcher()->dispatchScheduledTrigger(5, ['customer_id' => 42]);

        self::assertSame(['c5'], $executedTags);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testDispatchScheduledTriggerTreatsANegativeHoldoutAsNoHoldout(): void
    {
        $this->campaignCollectionFactory->method('create')->willReturn(
            $this->makeSingleCampaignCollection($this->makeCampaign(5, 'all', -5))
        );
        $this->conditionCollectionFactory->method('create')->willReturn($this->makeConditionCollection([]));
        $this->actionCollectionFactory->method('create')->willReturn($this->makeActionCollection([]));

        $this->holdoutSelector->expects(self::never())->method('isHeldOut');

        $this->makeDispatcher()->dispatchScheduledTrigger(5, ['customer_id' => 42]);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testResumeScheduledActionChecksTheCampaignIsStillEnabledAndLoadsOnlyItsActions(): void
    {
        $campaignCollection = $this->createMock(CampaignCollection::class);
        $campaignCollection->expects(self::once())->method('addIdsFilter')->with([1]);
        $campaignCollection->expects(self::once())->method('addEnabledFilter');
        $campaignCollection->method('getFirstItem')->willReturn($this->makeCampaign(1));
        $this->campaignCollectionFactory->method('create')->willReturn($campaignCollection);

        $resumeRow = $this->makeTagActionRow(1, 'resumed', 11, 20);
        $lookupCollection = $this->createStub(ActionCollection::class);
        $lookupCollection->method('addFieldToFilter')->willReturnSelf();
        $lookupCollection->method('getFirstItem')->willReturn($resumeRow);

        $mainCollection = $this->createMock(ActionCollection::class);
        $mainCollection->expects(self::once())->method('addCampaignFilter')->with(1)->willReturnSelf();
        $mainCollection->method('addFieldToFilter')->willReturnSelf();
        $mainCollection->method('getIterator')->willReturn(new \ArrayIterator([$resumeRow]));
        $this->actionCollectionFactory->method('create')->willReturnOnConsecutiveCalls($lookupCollection, $mainCollection);

        $executedTags = [];
        $this->recordTagActions($executedTags);

        $this->makeDispatcher()->resumeScheduledAction(1, 11, []);

        self::assertSame(['resumed'], $executedTags);
    }

    /**
     * After the resumed action, every later action in the chain runs, in order.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testResumeScheduledActionRunsEveryActionAfterTheResumedOne(): void
    {
        $this->makeResumeActionCollections(
            $this->makeTagActionRow(1, 'first', 11, 20),
            [
                $this->makeTagActionRow(1, 'first', 11, 20),
                $this->makeTagActionRow(1, 'second', 12, 30),
                $this->makeTagActionRow(1, 'third', 13, 40),
            ]
        );
        $executedTags = [];
        $this->recordTagActions($executedTags);

        $this->makeDispatcher()->resumeScheduledAction(1, 11, []);

        self::assertSame(['first', 'second', 'third'], $executedTags);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testResumeScheduledActionDoesNotQueryTheActionListWhenTheResumeRowIsGone(): void
    {
        $this->campaignCollectionFactory->method('create')->willReturn($this->makeCampaignCollection([$this->makeCampaign(1)]));

        $lookupCollection = $this->createStub(ActionCollection::class);
        $lookupCollection->method('addFieldToFilter')->willReturnSelf();
        $lookupCollection->method('getFirstItem')->willReturn($this->createStub(CampaignAction::class));
        $this->actionCollectionFactory = $this->createMock(ActionCollectionFactory::class);
        $this->actionCollectionFactory->expects(self::once())->method('create')->willReturn($lookupCollection);

        $this->makeDispatcher()->resumeScheduledAction(1, 999, []);
    }

    /**
     * The shared memo keys each plan by campaign AND action: (1, 23), (12, 3) and (1, 3) must
     * each get their own plan.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testResumeScheduledActionKeepsSeparatePlansPerCampaignAndActionInASharedMemo(): void
    {
        $this->campaignCollectionFactory->method('create')->willReturnCallback(
            fn () => $this->makeCampaignCollection([$this->makeCampaign(1)])
        );

        $collections = [];
        foreach ([[1, 23, 'c1-a23'], [12, 3, 'c12-a3'], [1, 3, 'c1-a3']] as [$campaignId, $actionId, $tag]) {
            $row = $this->makeTagActionRow($campaignId, $tag, $actionId, 10);
            $lookup = $this->createStub(ActionCollection::class);
            $lookup->method('addFieldToFilter')->willReturnSelf();
            $lookup->method('getFirstItem')->willReturn($row);
            $main = $this->createStub(ActionCollection::class);
            $main->method('addCampaignFilter')->willReturnSelf();
            $main->method('addFieldToFilter')->willReturnSelf();
            $main->method('getIterator')->willReturn(new \ArrayIterator([$row]));
            $collections[] = $lookup;
            $collections[] = $main;
        }
        $this->actionCollectionFactory->method('create')->willReturnOnConsecutiveCalls(...$collections);

        $executedTags = [];
        $this->recordTagActions($executedTags);

        $dispatcher = $this->makeDispatcher();
        $lookupMemo = [];
        $dispatcher->resumeScheduledAction(1, 23, [], $lookupMemo);
        $dispatcher->resumeScheduledAction(12, 3, [], $lookupMemo);
        $dispatcher->resumeScheduledAction(1, 3, [], $lookupMemo);

        self::assertSame(['c1-a23', 'c12-a3', 'c1-a3'], $executedTags);
    }

    /**
     * @param array<int, array<string, mixed>> $variants
     * @return list<string> tags the chosen variant's actions ran with
     */
    private function runSplitWithAssignment(array $variants, string $assignedKey): array
    {
        $this->triggerCollectionFactory->method('create')->willReturn($this->makeTriggerCollection([1]));
        $this->campaignCollectionFactory->method('create')->willReturn($this->makeCampaignCollection([$this->makeCampaign(1)]));
        $this->conditionCollectionFactory->method('create')->willReturn($this->makeConditionCollection([]));

        $splitAction = $this->createStub(CampaignAction::class);
        $splitAction->method('getCampaignId')->willReturn(1);
        $splitAction->method('getEntityId')->willReturn(20);
        $splitAction->method('getDelayMinutes')->willReturn(0);
        $splitAction->method('getData')->willReturnMap([['type', 'split']]);
        $splitAction->method('getParams')->willReturn(['variants' => $variants]);
        $this->actionCollectionFactory->method('create')->willReturn($this->makeActionCollection([$splitAction]));

        $executedTags = [];
        $this->recordTagActions($executedTags);

        // An earlier step of this chain already assigned the customer to $assignedKey.
        $this->makeDispatcher()->dispatch(
            'order_placed',
            ['customer_id' => 1, 'ordo_split_assignments' => [20 => $assignedKey]]
        );

        return $executedTags;
    }

    /**
     * @return array<string, mixed>
     */
    private function variant(string $key, mixed $weight): array
    {
        return ['key' => $key, 'weight' => $weight, 'actions' => [['type' => 'tag_customer', 'params' => ['tag' => 'variant-' . $key]]]];
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testDispatchSplitKeepsEveryValidVariantNotJustTheFirst(): void
    {
        self::assertSame(['variant-b'], $this->runSplitWithAssignment([$this->variant('a', 100), $this->variant('b', 0)], 'b'));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testDispatchSplitDropsAVariantWithAnEmptyKey(): void
    {
        self::assertSame(['variant-b'], $this->runSplitWithAssignment([$this->variant('', 100), $this->variant('b', 100)], ''));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testDispatchSplitDropsAVariantWhoseWeightIsNotANumber(): void
    {
        self::assertSame(['variant-b'], $this->runSplitWithAssignment([$this->variant('a', '100'), $this->variant('b', 100)], 'a'));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testDispatchStoresTheCustomerIdOnTheScheduledResumeRow(): void
    {
        $this->triggerCollectionFactory->method('create')->willReturn($this->makeTriggerCollection([1]));
        $this->campaignCollectionFactory->method('create')->willReturn($this->makeCampaignCollection([$this->makeCampaign(1)]));
        $this->conditionCollectionFactory->method('create')->willReturn($this->makeConditionCollection([]));

        $delayedAction = $this->createStub(CampaignAction::class);
        $delayedAction->method('getCampaignId')->willReturn(1);
        $delayedAction->method('getEntityId')->willReturn(42);
        $delayedAction->method('getDelayMinutes')->willReturn(60);
        $this->actionCollectionFactory->method('create')->willReturn($this->makeActionCollection([$delayedAction]));

        $resource = $this->createStub(\Magento\Framework\Model\ResourceModel\Db\AbstractDb::class);
        $scheduled = new CampaignScheduledAction(
            $this->createStub(\Magento\Framework\Model\Context::class),
            $this->createStub(\Magento\Framework\Registry::class),
            $resource
        );
        $this->campaignScheduledActionFactory->method('create')->willReturn($scheduled);

        $this->makeDispatcher()->dispatch('order_placed', ['customer_id' => '7']);

        self::assertSame(7, $scheduled->getData('customer_id'));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testACampaignIsSwitchedOffWhenItIsNotAmongTheEnabledOnes(): void
    {
        $collection = $this->createMock(CampaignCollection::class);
        $collection->expects(self::exactly(2))->method('addIdsFilter')->with([5]);
        $collection->expects(self::exactly(2))->method('addEnabledFilter');
        $collection->method('getSize')->willReturnOnConsecutiveCalls(1, 0);
        $this->campaignCollectionFactory->method('create')->willReturn($collection);

        self::assertFalse($this->makeDispatcher()->isSwitchedOff(5));
        self::assertTrue($this->makeDispatcher()->isSwitchedOff(5));
    }
}
