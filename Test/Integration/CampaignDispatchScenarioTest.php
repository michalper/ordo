<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\CacheInterface;
use Magento\Framework\App\Config\ReinitableConfigInterface;
use Magento\Framework\App\Config\Storage\WriterInterface as ConfigWriter;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\ObjectManagerInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use Magento\SalesRule\Model\CouponFactory;
use Magento\SalesRule\Model\ResourceModel\Coupon as CouponResource;
use Magento\SalesRule\Model\ResourceModel\Rule as RuleResource;
use Magento\SalesRule\Model\RuleFactory;
use Ordo\Automation\Model\Campaign\CampaignSaveProcessor;
use Ordo\Automation\Model\CampaignAction;
use Ordo\Automation\Model\CampaignActionFactory;
use Ordo\Automation\Model\CampaignCondition;
use Ordo\Automation\Model\CampaignConditionFactory;
use Ordo\Automation\Model\CampaignDispatcher;
use Ordo\Automation\Model\CampaignFactory;
use Ordo\Automation\Model\CampaignScheduledAction;
use Ordo\Automation\Model\CampaignTrigger;
use Ordo\Automation\Model\CampaignTriggerFactory;
use Ordo\Automation\Model\CustomerScoreManager;
use Ordo\Automation\Model\CustomerTagManager;
use Ordo\Automation\Model\LoyaltyPointsManager;
use Ordo\Automation\Model\ResourceModel\Campaign as CampaignResource;
use Ordo\Automation\Model\ResourceModel\Campaign\Action as CampaignActionResource;
use Ordo\Automation\Model\ResourceModel\Campaign\Condition as CampaignConditionResource;
use Ordo\Automation\Model\ResourceModel\Campaign\ScheduledAction as CampaignScheduledActionResource;
use Ordo\Automation\Model\ResourceModel\Campaign\ScheduledAction\CollectionFactory as ScheduledActionCollectionFactory;
use Ordo\Automation\Model\ResourceModel\Campaign\Trigger as CampaignTriggerResource;
use Ordo\Automation\Cron\RunScheduledCampaignActions;
use PHPUnit\Framework\TestCase;

/**
 * Real end-to-end coverage of the campaign engine — real DI, real dev database, no mocks on
 * the dispatch path. Deliberately bypasses the observer/queue layer (each test calls
 * CampaignDispatcher::dispatch() directly with a synthetic context) since that wiring is
 * covered separately by CampaignQueueWiringTest; this suite is about the engine itself:
 * every condition type, every action type, multi-condition AND, unknown-type fail-closed,
 * delayed chains + cron resume, multi-trigger campaigns, and the trigger->campaign cache.
 *
 * No transactional rollback (see magento-integration-test-lite) — every test tracks what it
 * creates and deletes it in tearDown().
 *
 * Run from the Magento root: vendor/bin/phpunit --bootstrap app/bootstrap.php
 * vendor/ordo/module-automation/Test/Integration/CampaignDispatchScenarioTest.php
 */
class CampaignDispatchScenarioTest extends TestCase
{
    private static ObjectManagerInterface $objectManager;

    private CampaignDispatcher $dispatcher;
    private CacheInterface $cache;
    private CustomerTagManager $tagManager;
    private CustomerScoreManager $scoreManager;
    private LoyaltyPointsManager $loyaltyPointsManager;

    /** @var int[] */
    private array $campaignIds = [];

    /** @var array{customerId: int, tag: string}[] */
    private array $tagsToClean = [];

    /** @var int[] */
    private array $scoresToClean = [];

    /** @var int[] */
    private array $customerIdsWithLoyaltyLedgerRows = [];

    private bool $loyaltyPointsEnabledConfigWritten = false;

    /** @var int[] */
    private array $ruleIdsToClean = [];

    public static function setUpBeforeClass(): void
    {
        require_once BP . '/app/bootstrap.php';
        $bootstrap = Bootstrap::create(BP, $_SERVER);
        self::$objectManager = $bootstrap->getObjectManager();
        self::$objectManager->get(\Magento\Framework\App\State::class)->setAreaCode('adminhtml');
        // Magento\Framework\Model\ActionValidator\RemoveAction refuses to delete a Customer
        // (it's on the "protected models" list, meant to stop accidental self-deletion in
        // request context) unless this registry flag is set — the standard escape hatch every
        // Magento integration test/cron/CLI context uses for cleanup deletes.
        self::$objectManager->get(\Magento\Framework\Registry::class)->register('isSecureArea', true);
    }

    protected function setUp(): void
    {
        $this->dispatcher = self::$objectManager->get(CampaignDispatcher::class);
        $this->cache = self::$objectManager->get(CacheInterface::class);
        $this->tagManager = self::$objectManager->get(CustomerTagManager::class);
        $this->scoreManager = self::$objectManager->get(CustomerScoreManager::class);
        $this->loyaltyPointsManager = self::$objectManager->get(LoyaltyPointsManager::class);
    }

    protected function tearDown(): void
    {
        foreach ($this->tagsToClean as $entry) {
            $this->tagManager->removeTag($entry['customerId'], $entry['tag']);
        }
        $this->tagsToClean = [];

        foreach ($this->scoresToClean as $customerId) {
            $resourceConnection = self::$objectManager->get(ResourceConnection::class);
            $resourceConnection->getConnection()->delete(
                $resourceConnection->getTableName('ordo_customer_score'),
                ['customer_id = ?' => $customerId]
            );
        }
        $this->scoresToClean = [];

        if ($this->customerIdsWithLoyaltyLedgerRows !== []) {
            $resourceConnection = self::$objectManager->get(ResourceConnection::class);
            $resourceConnection->getConnection()->delete(
                $resourceConnection->getTableName('ordo_loyalty_points_ledger'),
                ['customer_id IN (?)' => $this->customerIdsWithLoyaltyLedgerRows]
            );
        }
        $this->customerIdsWithLoyaltyLedgerRows = [];

        if ($this->loyaltyPointsEnabledConfigWritten) {
            self::$objectManager->get(ConfigWriter::class)->delete(
                'ordo_automation/loyalty_points/enabled',
                ScopeInterface::SCOPE_STORES,
                (int) self::$objectManager->get(StoreManagerInterface::class)->getStore()->getId()
            );
            self::$objectManager->get(ReinitableConfigInterface::class)->reinit();
            $this->loyaltyPointsEnabledConfigWritten = false;
        }

        foreach ($this->campaignIds as $campaignId) {
            $this->deleteCampaign($campaignId);
        }
        $this->campaignIds = [];

        foreach ($this->ruleIdsToClean as $ruleId) {
            $this->deleteRule($ruleId);
        }
        $this->ruleIdsToClean = [];
    }

    // --- fixture builders ------------------------------------------------------------------

    private function createCampaign(string $triggerEvent, bool $enabled = true): int
    {
        $campaignFactory = self::$objectManager->get(CampaignFactory::class);
        $campaignResource = self::$objectManager->get(CampaignResource::class);

        $campaign = $campaignFactory->create();
        $campaign->setName('Integration test campaign ' . uniqid('', true));
        $campaign->setEnabled($enabled);
        $campaignResource->save($campaign);
        $campaignId = (int) $campaign->getEntityId();
        $this->campaignIds[] = $campaignId;

        $triggerFactory = self::$objectManager->get(CampaignTriggerFactory::class);
        $triggerResource = self::$objectManager->get(CampaignTriggerResource::class);
        /** @var CampaignTrigger $trigger */
        $trigger = $triggerFactory->create();
        $trigger->setData(['campaign_id' => $campaignId, 'trigger_event' => $triggerEvent]);
        $triggerResource->save($trigger);

        return $campaignId;
    }

    private function addCondition(int $campaignId, string $type, array $params, int $sortOrder = 0): void
    {
        $factory = self::$objectManager->get(CampaignConditionFactory::class);
        $resource = self::$objectManager->get(CampaignConditionResource::class);
        /** @var CampaignCondition $condition */
        $condition = $factory->create();
        $condition->setData([
            'campaign_id' => $campaignId,
            'type' => $type,
            'params' => json_encode($params),
            'sort_order' => $sortOrder,
        ]);
        $resource->save($condition);
    }

    private function addAction(int $campaignId, string $type, array $params, int $sortOrder = 0, int $delayMinutes = 0): int
    {
        $factory = self::$objectManager->get(CampaignActionFactory::class);
        $resource = self::$objectManager->get(CampaignActionResource::class);
        /** @var CampaignAction $action */
        $action = $factory->create();
        $action->setData([
            'campaign_id' => $campaignId,
            'type' => $type,
            'params' => json_encode($params),
            'sort_order' => $sortOrder,
            'delay_minutes' => $delayMinutes,
        ]);
        $resource->save($action);

        return (int) $action->getEntityId();
    }

    private function createCustomer(?int $groupId = null): int
    {
        $customerRepository = self::$objectManager->get(\Magento\Customer\Api\CustomerRepositoryInterface::class);
        $customerFactory = self::$objectManager->get(\Magento\Customer\Api\Data\CustomerInterfaceFactory::class);

        $email = 'ordo-automation-test-' . uniqid('', true) . '@example.test';
        $customer = $customerFactory->create();
        $customer->setEmail($email);
        $customer->setFirstname('Integration');
        $customer->setLastname('Test');
        $customer->setWebsiteId((int) self::$objectManager->get(\Magento\Store\Model\StoreManagerInterface::class)->getWebsite()->getId());
        if ($groupId !== null) {
            $customer->setGroupId($groupId);
        }

        $saved = $customerRepository->save($customer);

        return (int) $saved->getId();
    }

    private function deleteCustomer(int $customerId): void
    {
        try {
            self::$objectManager->get(\Magento\Customer\Api\CustomerRepositoryInterface::class)->deleteById($customerId);
        } catch (\Throwable) {
            // Already gone or never fully committed — nothing left to clean up.
        }
    }

    private function createRule(): int
    {
        /** @var RuleFactory $ruleFactory */
        $ruleFactory = self::$objectManager->get(RuleFactory::class);
        $ruleResource = self::$objectManager->get(RuleResource::class);
        $storeManager = self::$objectManager->get(\Magento\Store\Model\StoreManagerInterface::class);

        $rule = $ruleFactory->create();
        $rule->setName('Integration test rule ' . uniqid('', true));
        $rule->setWebsiteIds([(int) $storeManager->getWebsite()->getId()]);
        $rule->setCustomerGroupIds([0, 1, 2, 3]);
        $rule->setCouponType(\Magento\SalesRule\Model\Rule::COUPON_TYPE_SPECIFIC);
        $rule->setSimpleAction('by_percent');
        $rule->setDiscountAmount(10);
        $rule->setIsActive(true);
        $rule->setFromDate(date('Y-m-d'));
        $ruleResource->save($rule);

        return (int) $rule->getRuleId();
    }

    private function deleteRule(int $ruleId): void
    {
        try {
            $ruleResource = self::$objectManager->get(RuleResource::class);
            $ruleFactory = self::$objectManager->get(RuleFactory::class);
            $rule = $ruleFactory->create();
            $ruleResource->load($rule, $ruleId);
            if ($rule->getRuleId()) {
                $ruleResource->delete($rule);
            }
        } catch (\Throwable) {
            // Best-effort cleanup only.
        }
    }

    private function deleteCampaign(int $campaignId): void
    {
        $campaignFactory = self::$objectManager->get(CampaignFactory::class);
        $campaignResource = self::$objectManager->get(CampaignResource::class);
        $campaign = $campaignFactory->create();
        $campaignResource->load($campaign, $campaignId);
        if ($campaign->getEntityId()) {
            // Triggers/conditions/actions/scheduled-actions cascade-delete via FK ON DELETE
            // CASCADE (etc/db_schema.xml) — no need to delete them individually.
            $campaignResource->delete($campaign);
        }
    }

    private function flushCampaignCache(): void
    {
        $this->cache->clean([CampaignDispatcher::CACHE_TAG]);
    }

    // --- conditions --------------------------------------------------------------------------

    public function testTagConditionSatisfiedAllowsActionToRun(): void
    {
        $customerId = $this->createCustomer();
        $tag = 'vip-' . uniqid('', true);
        $this->tagManager->addTag($customerId, $tag);
        $this->tagsToClean[] = ['customerId' => $customerId, 'tag' => $tag];

        $triggerEvent = 'test_tag_condition_' . uniqid('', true);
        $campaignId = $this->createCampaign($triggerEvent);
        $this->addCondition($campaignId, 'tag', ['tags' => [$tag]]);
        $resultTag = 'result-' . uniqid('', true);
        $this->addAction($campaignId, 'add_tag', ['tags' => [$resultTag]]);
        $this->tagsToClean[] = ['customerId' => $customerId, 'tag' => $resultTag];
        $this->flushCampaignCache();

        $this->dispatcher->dispatch($triggerEvent, ['customer_id' => $customerId]);

        self::assertTrue($this->tagManager->hasTag($customerId, $resultTag));
        $this->deleteCustomer($customerId);
    }

    public function testCustomerGroupConditionMatchesOnlyCustomersInTheSelectedGroup(): void
    {
        // Default Magento install: group 1 = General, group 2 = Wholesale.
        $wholesaleId = $this->createCustomer(2);
        $generalId = $this->createCustomer(1);

        $triggerEvent = 'test_customer_group_' . uniqid('', true);
        $campaignId = $this->createCampaign($triggerEvent);
        $this->addCondition($campaignId, 'customer_group_is', ['group_id' => '2']);
        $resultTag = 'wholesale-' . uniqid('', true);
        $this->addAction($campaignId, 'add_tag', ['tags' => [$resultTag]]);
        $this->tagsToClean[] = ['customerId' => $wholesaleId, 'tag' => $resultTag];
        $this->flushCampaignCache();

        $this->dispatcher->dispatch($triggerEvent, ['customer_id' => $wholesaleId]);
        $this->dispatcher->dispatch($triggerEvent, ['customer_id' => $generalId]);

        self::assertTrue($this->tagManager->hasTag($wholesaleId, $resultTag));
        self::assertFalse($this->tagManager->hasTag($generalId, $resultTag));

        // Segment side (bulk resolve) reads the same column.
        $resolved = self::$objectManager->get(\Ordo\Automation\Model\Campaign\Condition\CustomerGroupIs::class)
            ->resolveCustomerIds(['group_id' => '2']);
        self::assertContains($wholesaleId, $resolved);
        self::assertNotContains($generalId, $resolved);

        $this->deleteCustomer($wholesaleId);
        $this->deleteCustomer($generalId);
    }

    public function testRemoveTagActionRemovesOnlyTheListedTags(): void
    {
        $customerId = $this->createCustomer();
        $removedTag = 'cart-abandoner-' . uniqid('', true);
        $keptTag = 'vip-' . uniqid('', true);
        $this->tagManager->addTags($customerId, [$removedTag, $keptTag]);
        $this->tagsToClean[] = ['customerId' => $customerId, 'tag' => $removedTag];
        $this->tagsToClean[] = ['customerId' => $customerId, 'tag' => $keptTag];

        $triggerEvent = 'test_remove_tag_' . uniqid('', true);
        $campaignId = $this->createCampaign($triggerEvent);
        $this->addAction($campaignId, 'remove_tag', ['tags' => [$removedTag, 'never-had-' . uniqid('', true)]]);
        $this->flushCampaignCache();

        $this->dispatcher->dispatch($triggerEvent, ['customer_id' => $customerId]);

        self::assertFalse($this->tagManager->hasTag($customerId, $removedTag));
        self::assertTrue($this->tagManager->hasTag($customerId, $keptTag));
        $this->deleteCustomer($customerId);
    }

    /**
     * A condition group built in the Flow editor goes through the REAL admin save path
     * (CampaignSaveProcessor, the exact row shape campaign-flow-editor.js posts) and is then
     * evaluated by the real dispatcher: "has tag OR order total >= 100" as one group.
     */
    public function testFlowConditionGroupSavedThroughTheAdminPathEvaluatesAsAnOrGroup(): void
    {
        $taggedId = $this->createCustomer();
        $untaggedId = $this->createCustomer();
        $vipTag = 'vip-' . uniqid('', true);
        $this->tagManager->addTag($taggedId, $vipTag);
        $this->tagsToClean[] = ['customerId' => $taggedId, 'tag' => $vipTag];

        $triggerEvent = 'test_flow_group_' . uniqid('', true);
        $resultTag = 'group-hit-' . uniqid('', true);
        $campaign = self::$objectManager->get(CampaignSaveProcessor::class)->process([
            'name' => 'Flow group ' . $triggerEvent,
            'enabled' => '1',
            'triggers' => ['triggers' => [['trigger_event' => $triggerEvent]]],
            'conditions' => ['conditions' => [[
                'type' => 'group',
                'group_logic' => 'any',
                'group_conditions_json' => json_encode([
                    ['type' => 'tag', 'params' => ['tags' => [$vipTag]]],
                    ['type' => 'order_total_gte', 'params' => ['amount' => '100']],
                ]),
            ]]],
            'actions' => ['actions' => [['type' => 'add_tag', 'tags' => json_encode([$resultTag]), 'delay_minutes' => '0']]],
        ]);
        $this->campaignIds[] = (int) $campaign->getEntityId();

        $this->dispatcher->dispatch($triggerEvent, ['customer_id' => $taggedId, 'order_total' => 10.0]);
        $this->dispatcher->dispatch($triggerEvent, ['customer_id' => $untaggedId, 'order_total' => 10.0]);
        self::assertTrue($this->tagManager->hasTag($taggedId, $resultTag), 'tag branch of the OR group matches');
        self::assertFalse($this->tagManager->hasTag($untaggedId, $resultTag), 'neither branch matches');

        $this->dispatcher->dispatch($triggerEvent, ['customer_id' => $untaggedId, 'order_total' => 150.0]);
        self::assertTrue($this->tagManager->hasTag($untaggedId, $resultTag), 'order total branch matches');

        $this->tagsToClean[] = ['customerId' => $taggedId, 'tag' => $resultTag];
        $this->tagsToClean[] = ['customerId' => $untaggedId, 'tag' => $resultTag];
        $this->deleteCustomer($taggedId);
        $this->deleteCustomer($untaggedId);
    }

    public function testTagConditionNotSatisfiedSkipsAction(): void
    {
        $customerId = $this->createCustomer();

        $triggerEvent = 'test_tag_condition_fail_' . uniqid('', true);
        $campaignId = $this->createCampaign($triggerEvent);
        $this->addCondition($campaignId, 'tag', ['tags' => ['never-added-' . uniqid('', true)]]);
        $resultTag = 'result-' . uniqid('', true);
        $this->addAction($campaignId, 'add_tag', ['tags' => [$resultTag]]);
        $this->flushCampaignCache();

        $this->dispatcher->dispatch($triggerEvent, ['customer_id' => $customerId]);

        self::assertFalse($this->tagManager->hasTag($customerId, $resultTag));
        $this->deleteCustomer($customerId);
    }

    public function testOrderTotalConditionReadsFromContextWithoutAnyDbLookup(): void
    {
        $customerId = $this->createCustomer();

        $triggerEvent = 'test_order_total_' . uniqid('', true);
        $campaignId = $this->createCampaign($triggerEvent);
        $this->addCondition($campaignId, 'order_total_gte', ['amount' => '100']);
        $resultTag = 'big-spender-' . uniqid('', true);
        $this->addAction($campaignId, 'add_tag', ['tags' => [$resultTag]]);
        $this->flushCampaignCache();

        $this->dispatcher->dispatch($triggerEvent, ['customer_id' => $customerId, 'order_total' => 50.0]);
        self::assertFalse($this->tagManager->hasTag($customerId, $resultTag), 'below threshold must not tag');

        $this->dispatcher->dispatch($triggerEvent, ['customer_id' => $customerId, 'order_total' => 150.0]);
        self::assertTrue($this->tagManager->hasTag($customerId, $resultTag), 'above threshold must tag');

        $this->tagsToClean[] = ['customerId' => $customerId, 'tag' => $resultTag];
        $this->deleteCustomer($customerId);
    }

    /**
     * order_refunded's context carries both the order's own total and the credit memo's
     * refund_total - a small partial refund on a big order must not pass the refund threshold.
     */
    public function testRefundTotalConditionGatesOnTheRefundNotTheOrderTotal(): void
    {
        $customerId = $this->createCustomer();

        $triggerEvent = 'test_refund_total_' . uniqid('', true);
        $campaignId = $this->createCampaign($triggerEvent);
        $this->addCondition($campaignId, 'refund_total_gte', ['amount' => '100']);
        $resultTag = 'big-refund-' . uniqid('', true);
        $this->addAction($campaignId, 'add_tag', ['tags' => [$resultTag]]);
        $this->flushCampaignCache();

        $this->dispatcher->dispatch(
            $triggerEvent,
            ['customer_id' => $customerId, 'order_total' => 500.0, 'refund_total' => 20.0]
        );
        self::assertFalse($this->tagManager->hasTag($customerId, $resultTag), 'small refund must not tag');

        $this->dispatcher->dispatch(
            $triggerEvent,
            ['customer_id' => $customerId, 'order_total' => 500.0, 'refund_total' => 150.0]
        );
        self::assertTrue($this->tagManager->hasTag($customerId, $resultTag), 'large refund must tag');

        $this->tagsToClean[] = ['customerId' => $customerId, 'tag' => $resultTag];
        $this->deleteCustomer($customerId);
    }

    public function testACampaignForGuestsLeavesCustomersOrdersAlone(): void
    {
        $customerId = $this->createCustomer();
        $triggerEvent = 'test_order_placed_by_' . uniqid('', true);
        $tags = [];
        foreach (['guest', 'customer'] as $buyer) {
            $campaignId = $this->createCampaign($triggerEvent);
            $this->addCondition($campaignId, 'order_placed_by', ['buyer' => $buyer]);
            $tags[$buyer] = $buyer . '-order-' . uniqid('', true);
            $this->addAction($campaignId, 'add_tag', ['tags' => [$tags[$buyer]]]);
        }
        $this->flushCampaignCache();

        $this->dispatcher->dispatch($triggerEvent, ['customer_id' => $customerId, 'order_id' => 1]);

        self::assertFalse($this->tagManager->hasTag($customerId, $tags['guest']));
        self::assertTrue($this->tagManager->hasTag($customerId, $tags['customer']));

        $this->tagsToClean[] = ['customerId' => $customerId, 'tag' => $tags['customer']];
        $this->deleteCustomer($customerId);
    }

    public function testMultipleConditionsMustAllBeSatisfied(): void
    {
        $customerId = $this->createCustomer();
        $tag = 'segment-' . uniqid('', true);
        $this->tagManager->addTag($customerId, $tag);
        $this->tagsToClean[] = ['customerId' => $customerId, 'tag' => $tag];

        $triggerEvent = 'test_multi_condition_' . uniqid('', true);
        $campaignId = $this->createCampaign($triggerEvent);
        $this->addCondition($campaignId, 'tag', ['tags' => [$tag]], 0);
        $this->addCondition($campaignId, 'order_total_gte', ['amount' => '100'], 1);
        $resultTag = 'qualified-' . uniqid('', true);
        $this->addAction($campaignId, 'add_tag', ['tags' => [$resultTag]]);
        $this->flushCampaignCache();

        // Has the tag but not the order total — AND must fail.
        $this->dispatcher->dispatch($triggerEvent, ['customer_id' => $customerId, 'order_total' => 10.0]);
        self::assertFalse($this->tagManager->hasTag($customerId, $resultTag));

        // Both satisfied now.
        $this->dispatcher->dispatch($triggerEvent, ['customer_id' => $customerId, 'order_total' => 500.0]);
        self::assertTrue($this->tagManager->hasTag($customerId, $resultTag));

        $this->tagsToClean[] = ['customerId' => $customerId, 'tag' => $resultTag];
        $this->deleteCustomer($customerId);
    }

    public function testUnknownConditionTypeFailsClosedWithoutBreakingOtherCampaigns(): void
    {
        $customerId = $this->createCustomer();

        $triggerEvent = 'test_unknown_condition_' . uniqid('', true);

        $brokenCampaignId = $this->createCampaign($triggerEvent);
        $this->addCondition($brokenCampaignId, 'this_type_does_not_exist', []);
        $neverTag = 'never-' . uniqid('', true);
        $this->addAction($brokenCampaignId, 'add_tag', ['tags' => [$neverTag]]);

        $healthyCampaignId = $this->createCampaign($triggerEvent);
        $healthyTag = 'healthy-' . uniqid('', true);
        $this->addAction($healthyCampaignId, 'add_tag', ['tags' => [$healthyTag]]);

        $this->flushCampaignCache();

        $this->dispatcher->dispatch($triggerEvent, ['customer_id' => $customerId]);

        self::assertFalse($this->tagManager->hasTag($customerId, $neverTag), 'unknown condition type must fail closed');
        self::assertTrue($this->tagManager->hasTag($customerId, $healthyTag), 'a broken campaign must not break other campaigns on the same trigger');

        $this->tagsToClean[] = ['customerId' => $customerId, 'tag' => $healthyTag];
        $this->deleteCustomer($customerId);
    }

    public function testUnknownActionTypeIsLoggedAndSkippedWithoutThrowing(): void
    {
        $customerId = $this->createCustomer();

        $triggerEvent = 'test_unknown_action_' . uniqid('', true);
        $campaignId = $this->createCampaign($triggerEvent);
        $this->addAction($campaignId, 'this_action_does_not_exist', [], 0);
        $this->flushCampaignCache();

        // Must not throw — the whole point of fail-closed is dispatch() completing normally.
        $this->dispatcher->dispatch($triggerEvent, ['customer_id' => $customerId]);

        $this->deleteCustomer($customerId);
        self::assertTrue(true);
    }

    // --- actions -------------------------------------------------------------------------

    public function testGenerateCouponActionCreatesARealCouponRow(): void
    {
        $customerId = $this->createCustomer();
        $ruleId = $this->createRule();
        $this->ruleIdsToClean[] = $ruleId;

        $triggerEvent = 'test_generate_coupon_' . uniqid('', true);
        $campaignId = $this->createCampaign($triggerEvent);
        $prefix = 'ITEST' . substr(uniqid('', false), -6);
        $this->addAction($campaignId, 'generate_coupon', ['rule_id' => (string) $ruleId, 'prefix' => $prefix]);
        $this->flushCampaignCache();

        $this->dispatcher->dispatch($triggerEvent, ['customer_id' => $customerId]);

        $couponCollectionFactory = self::$objectManager->get(\Magento\SalesRule\Model\ResourceModel\Coupon\CollectionFactory::class);
        $collection = $couponCollectionFactory->create();
        $collection->addFieldToFilter('rule_id', $ruleId);
        $collection->addFieldToFilter('code', ['like' => $prefix . '%']);

        self::assertCount(1, $collection, 'generate_coupon must create exactly one real salesrule_coupon row');

        /** @var \Magento\SalesRule\Model\Coupon $coupon */
        $coupon = $collection->getFirstItem();
        self::assertSame($ruleId, (int) $coupon->getRuleId());

        // ADR 0028: dispatch() stamps context['campaign_id'] before running any action (see
        // CampaignDispatcher's own docblock) - this is the real, end-to-end proof that
        // GenerateCoupon/CouponGenerator actually picks it up and logs it, not just a mocked
        // unit-level assertion that the right arguments were passed around.
        $connection = self::$objectManager->get(\Magento\Framework\App\ResourceConnection::class)->getConnection();
        $logTable = self::$objectManager->get(\Magento\Framework\App\ResourceConnection::class)
            ->getTableName('ordo_coupon_campaign_log');
        $loggedCampaignId = $connection->fetchOne(
            $connection->select()->from($logTable, ['campaign_id'])->where('coupon_id = ?', (int) $coupon->getId())
        );
        self::assertSame($campaignId, (int) $loggedCampaignId, 'generate_coupon must log which campaign generated this coupon');
        $connection->delete($logTable, ['coupon_id = ?' => (int) $coupon->getId()]);

        self::$objectManager->get(CouponResource::class)->delete($coupon);
        $this->deleteCustomer($customerId);
    }

    public function testAddPointsActionIncrementsARealScoreAcrossMultipleDispatches(): void
    {
        $customerId = $this->createCustomer();
        $this->scoresToClean[] = $customerId;

        $triggerEvent = 'test_add_points_' . uniqid('', true);
        $campaignId = $this->createCampaign($triggerEvent);
        $this->addAction($campaignId, 'add_points', ['points' => '10']);
        $this->flushCampaignCache();

        $this->dispatcher->dispatch($triggerEvent, ['customer_id' => $customerId]);
        self::assertSame(10, $this->scoreManager->getScore($customerId));

        // A second dispatch accumulates on top of the first — proves the UPSERT increments
        // rather than overwriting.
        $this->dispatcher->dispatch($triggerEvent, ['customer_id' => $customerId]);
        self::assertSame(20, $this->scoreManager->getScore($customerId));

        $this->deleteCustomer($customerId);
    }

    /**
     * The real-mix-up regression this action's own ADR 0089 exists to close: add_points (above)
     * and add_loyalty_points must award two genuinely separate balances, never the same one.
     */
    public function testAddLoyaltyPointsActionAwardsARealLedgerBalanceDistinctFromAddPoints(): void
    {
        // A real, persisted config write + reinit - same technique LoyaltyWalletPassEndpointTest's
        // own writeConfig() already establishes. A plain MutableScopeConfig::setValue(..., SCOPE_STORE)
        // override with no explicit scope code is a documented, already-fixed-elsewhere trap in
        // this codebase (see AGENTS.md's "Multi-store store-scoped sends" note) - it doesn't
        // reliably affect a later isSetFlag(..., SCOPE_STORE, $storeId) read for the real store id.
        $storeId = (int) self::$objectManager->get(StoreManagerInterface::class)->getStore()->getId();
        $configWriter = self::$objectManager->get(ConfigWriter::class);
        $configWriter->save('ordo_automation/loyalty_points/enabled', 1, ScopeInterface::SCOPE_STORES, $storeId);
        self::$objectManager->get(ReinitableConfigInterface::class)->reinit();
        $this->loyaltyPointsEnabledConfigWritten = true;

        $customerId = $this->createCustomer();
        $this->scoresToClean[] = $customerId;
        $this->customerIdsWithLoyaltyLedgerRows[] = $customerId;

        $triggerEvent = 'test_add_loyalty_points_' . uniqid('', true);
        $campaignId = $this->createCampaign($triggerEvent);
        $this->addAction($campaignId, 'add_loyalty_points', ['points' => '100']);
        $this->flushCampaignCache();

        $this->dispatcher->dispatch($triggerEvent, ['customer_id' => $customerId]);
        self::assertSame(100, $this->loyaltyPointsManager->getBalance($customerId));

        // A second dispatch accumulates on top of the first - not idempotent by design (see
        // AddLoyaltyPoints's own docblock), unlike add_points which the earlier test proves
        // behaves the same way for its own, separate balance.
        $this->dispatcher->dispatch($triggerEvent, ['customer_id' => $customerId]);
        self::assertSame(200, $this->loyaltyPointsManager->getBalance($customerId));

        // The two balances are genuinely separate systems, not the same number read two ways.
        self::assertSame(0, $this->scoreManager->getScore($customerId));

        $this->deleteCustomer($customerId);
    }

    public function testScoreAtLeastConditionGatesTheActionOnARealAccumulatedScore(): void
    {
        $customerId = $this->createCustomer();
        $this->scoresToClean[] = $customerId;
        $this->scoreManager->addPoints($customerId, 40);

        $triggerEvent = 'test_score_at_least_' . uniqid('', true);
        $campaignId = $this->createCampaign($triggerEvent);
        $this->addCondition($campaignId, 'score_at_least', ['threshold' => '50']);
        $resultTag = 'high-scorer-' . uniqid('', true);
        $this->addAction($campaignId, 'add_tag', ['tags' => [$resultTag]]);
        $this->tagsToClean[] = ['customerId' => $customerId, 'tag' => $resultTag];
        $this->flushCampaignCache();

        // Below threshold — condition must not be satisfied yet.
        $this->dispatcher->dispatch($triggerEvent, ['customer_id' => $customerId]);
        self::assertFalse($this->tagManager->hasTag($customerId, $resultTag));

        // Cross the threshold for real, then dispatch again.
        $this->scoreManager->addPoints($customerId, 15);
        $this->dispatcher->dispatch($triggerEvent, ['customer_id' => $customerId]);
        self::assertTrue($this->tagManager->hasTag($customerId, $resultTag));

        $this->deleteCustomer($customerId);
    }

    // --- delayed actions / cron resume ----------------------------------------------------

    public function testDelayedActionIsResumedByCronAfterRunAtPasses(): void
    {
        $customerId = $this->createCustomer();

        $triggerEvent = 'test_delay_chain_' . uniqid('', true);
        $campaignId = $this->createCampaign($triggerEvent);
        $immediateTag = 'immediate-' . uniqid('', true);
        $delayedTag = 'delayed-' . uniqid('', true);
        $this->addAction($campaignId, 'add_tag', ['tags' => [$immediateTag]], 0, 0);
        $this->addAction($campaignId, 'add_tag', ['tags' => [$delayedTag]], 1, 1440);
        $this->flushCampaignCache();

        $this->dispatcher->dispatch($triggerEvent, ['customer_id' => $customerId]);

        self::assertTrue($this->tagManager->hasTag($customerId, $immediateTag), 'the action before the delay must run immediately');
        self::assertFalse($this->tagManager->hasTag($customerId, $delayedTag), 'the delayed action must not run yet');

        $scheduledCollectionFactory = self::$objectManager->get(ScheduledActionCollectionFactory::class);
        $scheduledCollection = $scheduledCollectionFactory->create();
        $scheduledCollection->addFieldToFilter('campaign_id', $campaignId);
        self::assertCount(1, $scheduledCollection, 'exactly one scheduled_action row must exist for the delayed action');

        /** @var CampaignScheduledAction $scheduled */
        $scheduled = $scheduledCollection->getFirstItem();
        $scheduledResource = self::$objectManager->get(CampaignScheduledActionResource::class);

        // Simulate time passing without waiting a real 24h — back-date run_at directly.
        $scheduled->setRunAt(date('Y-m-d H:i:s', strtotime('-5 minutes')));
        $scheduledResource->save($scheduled);

        $cron = self::$objectManager->get(RunScheduledCampaignActions::class);
        $cron->execute();

        self::assertTrue($this->tagManager->hasTag($customerId, $delayedTag), 'the cron must resume and run the delayed action once run_at has passed');

        $this->tagsToClean[] = ['customerId' => $customerId, 'tag' => $immediateTag];
        $this->tagsToClean[] = ['customerId' => $customerId, 'tag' => $delayedTag];
        $this->deleteCustomer($customerId);
    }

    // --- multi-trigger -----------------------------------------------------------------------

    public function testCampaignFiresOnEitherOfItsMultipleTriggerEvents(): void
    {
        $customerId = $this->createCustomer();

        $eventA = 'test_multi_trigger_a_' . uniqid('', true);
        $eventB = 'test_multi_trigger_b_' . uniqid('', true);

        $campaignId = $this->createCampaign($eventA);
        $triggerFactory = self::$objectManager->get(CampaignTriggerFactory::class);
        $triggerResource = self::$objectManager->get(CampaignTriggerResource::class);
        /** @var CampaignTrigger $secondTrigger */
        $secondTrigger = $triggerFactory->create();
        $secondTrigger->setData(['campaign_id' => $campaignId, 'trigger_event' => $eventB]);
        $triggerResource->save($secondTrigger);

        $tag = 'multi-trigger-' . uniqid('', true);
        $this->addAction($campaignId, 'add_tag', ['tags' => [$tag]]);
        $this->flushCampaignCache();

        $this->dispatcher->dispatch($eventB, ['customer_id' => $customerId]);

        self::assertTrue($this->tagManager->hasTag($customerId, $tag), 'the campaign must fire on its second trigger event too, not just the first');

        $this->tagsToClean[] = ['customerId' => $customerId, 'tag' => $tag];
        $this->deleteCustomer($customerId);
    }

    // --- cache ---------------------------------------------------------------------------

    public function testTriggerCampaignLookupIsCachedUntilExplicitlyInvalidated(): void
    {
        $customerId = $this->createCustomer();

        $triggerEvent = 'test_cache_' . uniqid('', true);
        $campaignId = $this->createCampaign($triggerEvent);
        $tag = 'cached-run-' . uniqid('', true);
        $this->addAction($campaignId, 'add_tag', ['tags' => [$tag]]);
        $this->flushCampaignCache();

        $this->dispatcher->dispatch($triggerEvent, ['customer_id' => $customerId]);
        self::assertTrue($this->tagManager->hasTag($customerId, $tag));
        $this->tagManager->removeTag($customerId, $tag);

        // Disable the campaign via the resource model directly (bypassing CampaignRepository /
        // the admin controller, which are what actually clean the cache) — this proves the
        // dispatcher is reading a CACHED answer, not re-querying the database every time.
        $campaignFactory = self::$objectManager->get(CampaignFactory::class);
        $campaignResource = self::$objectManager->get(CampaignResource::class);
        $campaign = $campaignFactory->create();
        $campaignResource->load($campaign, $campaignId);
        $campaign->setEnabled(false);
        $campaignResource->save($campaign);

        $this->dispatcher->dispatch($triggerEvent, ['customer_id' => $customerId]);
        self::assertTrue(
            $this->tagManager->hasTag($customerId, $tag),
            'the dispatcher must still be serving the stale cached "enabled" answer'
        );
        $this->tagManager->removeTag($customerId, $tag);

        // Now explicitly invalidate — the disabled campaign must stop firing.
        $this->flushCampaignCache();
        $this->dispatcher->dispatch($triggerEvent, ['customer_id' => $customerId]);
        self::assertFalse(
            $this->tagManager->hasTag($customerId, $tag),
            'after invalidation the dispatcher must see the campaign is now disabled'
        );

        $this->deleteCustomer($customerId);
    }
}
