<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\CustomerInterfaceFactory;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\CacheInterface;
use Magento\Framework\App\MutableScopeConfig;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\ObjectManagerInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use Ordo\Automation\Cron\DispatchCustomerInactiveCampaigns;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\Campaign;
use Ordo\Automation\Model\CampaignActionFactory;
use Ordo\Automation\Model\CampaignDispatcher;
use Ordo\Automation\Model\CampaignFactory;
use Ordo\Automation\Model\CampaignTrigger;
use Ordo\Automation\Model\CampaignTriggerFactory;
use Ordo\Automation\Model\CustomerTagManager;
use Ordo\Automation\Model\ResourceModel\Campaign as CampaignResource;
use Ordo\Automation\Model\ResourceModel\Campaign\Action as CampaignActionResource;
use Ordo\Automation\Model\ResourceModel\Campaign\Trigger as CampaignTriggerResource;
use PHPUnit\Framework\TestCase;

/**
 * Real DI/DB coverage for ADR 0030's customer_inactive trigger - proves the full path a unit
 * test with a mocked connection can't: a real campaign (trigger params persisted as real JSON,
 * same CampaignSaveProcessor::TRIGGER_FIELDS_BY_TYPE allow-list path a real admin save goes
 * through would use) with a real add_tag action, a real customer whose registration is backdated
 * past the trigger's own `days` threshold, scanned and dispatched by the real cron class, ending
 * in a real ordo_customer_tag row - plus the cooldown claim actually preventing a second
 * dispatch on an immediate re-run.
 *
 * Run from the Magento root: vendor/bin/phpunit --bootstrap app/bootstrap.php
 * vendor/michalper/ordo/Test/Integration/DispatchCustomerInactiveCampaignsTest.php
 */
class DispatchCustomerInactiveCampaignsTest extends TestCase
{
    private static ObjectManagerInterface $objectManager;

    /** @var int[] */
    private array $campaignIds = [];

    /** @var int[] */
    private array $customerIds = [];

    /** @var int[] */
    private array $orderIds = [];

    public static function setUpBeforeClass(): void
    {
        require_once BP . '/app/bootstrap.php';
        $bootstrap = Bootstrap::create(BP, $_SERVER);
        self::$objectManager = $bootstrap->getObjectManager();
        self::$objectManager->get(\Magento\Framework\App\State::class)->setAreaCode('adminhtml');
        self::$objectManager->get(\Magento\Framework\Registry::class)->register('isSecureArea', true);
    }

    /**
     * Real magento-integration-test-lite MutableScopeConfig override: $objectManager->get(
     * MutableScopeConfig::class)->setValue(...) does NOT affect what Helper\Config's own injected
     * ScopeConfigInterface sees in this install - they resolve to two genuinely different object
     * instances (confirmed via a real CI run of this exact test). The only way proven to actually
     * work is constructing the SAME MutableScopeConfig instance and passing it explicitly as
     * Helper\Config's own scopeConfig constructor argument, then passing THAT Config instance
     * into the cron under test - same pattern CampaignSendSmsActionTest::
     * createConfigWithSmsEnabled() already established.
     */
    private function makeEnabledConfig(): Config
    {
        $scopeConfig = self::$objectManager->create(MutableScopeConfig::class);
        $scopeConfig->setValue(
            'ordo_automation/customer_inactive_trigger/enabled',
            1,
            ScopeInterface::SCOPE_STORE,
            '1'
        );
        $scopeConfig->setValue(
            'ordo_automation/customer_inactive_trigger/refire_cooldown_days',
            30,
            ScopeInterface::SCOPE_STORE,
            '1'
        );

        return self::$objectManager->create(Config::class, ['scopeConfig' => $scopeConfig]);
    }

    private function makeCron(): DispatchCustomerInactiveCampaigns
    {
        return self::$objectManager->create(DispatchCustomerInactiveCampaigns::class, [
            'config' => $this->makeEnabledConfig(),
        ]);
    }

    protected function tearDown(): void
    {
        $connection = self::$objectManager->get(ResourceConnection::class)->getConnection();
        $connection->delete(
            self::$objectManager->get(ResourceConnection::class)->getTableName('ordo_customer_inactive_trigger_claim'),
            ['customer_id IN (?)' => $this->customerIds ?: [0]]
        );

        if ($this->orderIds !== []) {
            $connection->delete(
                self::$objectManager->get(ResourceConnection::class)->getTableName('sales_order'),
                ['entity_id IN (?)' => $this->orderIds]
            );
            $this->orderIds = [];
        }

        $campaignResource = self::$objectManager->get(CampaignResource::class);
        $campaignFactory = self::$objectManager->get(CampaignFactory::class);
        foreach ($this->campaignIds as $campaignId) {
            /** @var Campaign $campaign */
            $campaign = $campaignFactory->create();
            $campaignResource->load($campaign, $campaignId);
            if ($campaign->getId()) {
                $campaignResource->delete($campaign);
            }
        }
        $this->campaignIds = [];

        $customerRepository = self::$objectManager->get(CustomerRepositoryInterface::class);
        foreach ($this->customerIds as $customerId) {
            try {
                $customerRepository->deleteById($customerId);
            } catch (\Throwable $e) {
                // Best-effort cleanup only.
            }
        }
        $this->customerIds = [];
    }

    private function createCampaignWithInactiveTrigger(int $days): int
    {
        $campaignFactory = self::$objectManager->get(CampaignFactory::class);
        $campaignResource = self::$objectManager->get(CampaignResource::class);

        /** @var Campaign $campaign */
        $campaign = $campaignFactory->create();
        $campaign->setName('Customer inactive trigger test ' . uniqid('', true));
        $campaign->setEnabled(true);
        $campaignResource->save($campaign);
        $campaignId = (int) $campaign->getEntityId();
        $this->campaignIds[] = $campaignId;

        $triggerFactory = self::$objectManager->get(CampaignTriggerFactory::class);
        $triggerResource = self::$objectManager->get(CampaignTriggerResource::class);
        /** @var CampaignTrigger $trigger */
        $trigger = $triggerFactory->create();
        $trigger->setData([
            'campaign_id' => $campaignId,
            'trigger_event' => 'customer_inactive',
            'params' => json_encode(['days' => $days]),
        ]);
        $triggerResource->save($trigger);

        $actionFactory = self::$objectManager->get(CampaignActionFactory::class);
        $actionResource = self::$objectManager->get(CampaignActionResource::class);
        $action = $actionFactory->create();
        $action->setData([
            'campaign_id' => $campaignId,
            'type' => 'add_tag',
            'params' => json_encode(['tags' => ['win_back_candidate']]),
            'sort_order' => 0,
            'delay_minutes' => 0,
        ]);
        $actionResource->save($action);

        return $campaignId;
    }

    private function createCustomerRegisteredDaysAgo(int $daysAgo): int
    {
        $customerRepository = self::$objectManager->get(CustomerRepositoryInterface::class);
        $customerFactory = self::$objectManager->get(CustomerInterfaceFactory::class);
        $storeManager = self::$objectManager->get(StoreManagerInterface::class);

        $email = 'ordo-inactive-trigger-test-' . uniqid('', true) . '@example.test';
        $customer = $customerFactory->create();
        $customer->setEmail($email);
        $customer->setFirstname('Inactive');
        $customer->setLastname('Test');
        $customer->setWebsiteId((int) $storeManager->getWebsite()->getId());
        $saved = $customerRepository->save($customer);
        $customerId = (int) $saved->getId();
        $this->customerIds[] = $customerId;

        // Same direct-UPDATE backdating technique Test\Mftf\Helper\OrderBackdateHelper already
        // uses for sales_order - customer_entity.created_at has no setter path through the
        // repository that accepts an arbitrary past date.
        $connection = self::$objectManager->get(ResourceConnection::class)->getConnection();
        $connection->update(
            self::$objectManager->get(ResourceConnection::class)->getTableName('customer_entity'),
            ['created_at' => date('Y-m-d H:i:s', (int) strtotime("-{$daysAgo} days"))],
            ['entity_id = ?' => $customerId]
        );

        return $customerId;
    }

    private function claimTable(): string
    {
        return self::$objectManager->get(ResourceConnection::class)
            ->getTableName('ordo_customer_inactive_trigger_claim');
    }

    private function claimCount(int $customerId, int $campaignId): int
    {
        $connection = self::$objectManager->get(ResourceConnection::class)->getConnection();

        return (int) $connection->fetchOne(
            $connection->select()->from($this->claimTable(), 'COUNT(*)')
                ->where('customer_id = ?', $customerId)
                ->where('campaign_id = ?', $campaignId)
        );
    }

    /**
     * Moves every existing claim for this pair back in time, as if it had fired $daysAgo days ago.
     */
    private function backdateClaims(int $customerId, int $campaignId, int $daysAgo): void
    {
        self::$objectManager->get(ResourceConnection::class)->getConnection()->update(
            $this->claimTable(),
            ['fired_at' => date('Y-m-d H:i:s', (int) strtotime("-{$daysAgo} days"))],
            ['customer_id = ?' => $customerId, 'campaign_id = ?' => $campaignId]
        );
    }

    private function createOrderPlacedDaysAgo(int $customerId, int $daysAgo): void
    {
        $resource = self::$objectManager->get(ResourceConnection::class);
        $connection = $resource->getConnection();
        $connection->insert($resource->getTableName('sales_order'), [
            'customer_id' => $customerId,
            'state' => 'complete',
            'status' => 'complete',
            'grand_total' => 10.0,
            'created_at' => date('Y-m-d H:i:s', (int) strtotime("-{$daysAgo} days")),
            'increment_id' => 'ORDOINACTIVE-' . uniqid('', true),
        ]);
        $this->orderIds[] = (int) $connection->lastInsertId($resource->getTableName('sales_order'));
    }

    /**
     * Regression: a customer who never came back used to get the same win-back again every time
     * the refire cooldown passed - one inactivity spell must fire only once.
     */
    public function testDoesNotRefireAfterTheCooldownForACustomerWhoNeverCameBack(): void
    {
        $campaignId = $this->createCampaignWithInactiveTrigger(days: 30);
        $this->flushCampaignCache();
        $customerId = $this->createCustomerRegisteredDaysAgo(daysAgo: 200);

        $cron = $this->makeCron();
        $cron->execute();
        self::assertSame(1, $this->claimCount($customerId, $campaignId));

        // Well past the 30-day cooldown, still no order since.
        $this->backdateClaims($customerId, $campaignId, daysAgo: 100);
        $cron->execute();

        self::assertSame(
            1,
            $this->claimCount($customerId, $campaignId),
            'A customer still in the same inactivity spell must not get the campaign again.'
        );
    }

    public function testRefiresOnceTheCustomerOrderedAgainAndWentInactiveOnceMore(): void
    {
        $campaignId = $this->createCampaignWithInactiveTrigger(days: 30);
        $this->flushCampaignCache();
        $customerId = $this->createCustomerRegisteredDaysAgo(daysAgo: 200);

        $cron = $this->makeCron();
        $cron->execute();
        $this->backdateClaims($customerId, $campaignId, daysAgo: 150);

        // Came back 100 days ago (after the first fire), then went quiet again for 100 days.
        $this->createOrderPlacedDaysAgo($customerId, daysAgo: 100);
        $cron->execute();

        self::assertSame(2, $this->claimCount($customerId, $campaignId));
    }

    /**
     * The refire cooldown still applies as a minimum gap on top: a new inactivity spell that
     * starts sooner than the cooldown after the last fire waits for the cooldown to pass.
     */
    public function testDoesNotRefireWithinTheCooldownEvenAfterANewInactivitySpell(): void
    {
        $campaignId = $this->createCampaignWithInactiveTrigger(days: 10);
        $this->flushCampaignCache();
        $customerId = $this->createCustomerRegisteredDaysAgo(daysAgo: 200);

        $cron = $this->makeCron();
        $cron->execute();
        // Fired 25 days ago (cooldown is 30), ordered again 20 days ago, inactive again since.
        $this->backdateClaims($customerId, $campaignId, daysAgo: 25);
        $this->createOrderPlacedDaysAgo($customerId, daysAgo: 20);
        $cron->execute();

        self::assertSame(1, $this->claimCount($customerId, $campaignId));
    }

    private function flushCampaignCache(): void
    {
        self::$objectManager->get(CacheInterface::class)->clean([CampaignDispatcher::CACHE_TAG]);
    }

    public function testDispatchesAndAppliesTheConfiguredActionForAnInactiveCustomer(): void
    {
        $campaignId = $this->createCampaignWithInactiveTrigger(days: 30);
        $this->flushCampaignCache();
        $customerId = $this->createCustomerRegisteredDaysAgo(daysAgo: 45);

        $this->makeCron()->execute();

        $tagManager = self::$objectManager->get(CustomerTagManager::class);
        self::assertContains(
            $customerId,
            $tagManager->getCustomerIdsWithTagFromSet([$customerId], 'win_back_candidate'),
            'The real add_tag action must have run for this genuinely-inactive customer.'
        );

        $connection = self::$objectManager->get(ResourceConnection::class)->getConnection();
        $claimTable = self::$objectManager->get(ResourceConnection::class)
            ->getTableName('ordo_customer_inactive_trigger_claim');
        $claimCount = (int) $connection->fetchOne(
            $connection->select()->from($claimTable, 'COUNT(*)')
                ->where('customer_id = ?', $customerId)
                ->where('campaign_id = ?', $campaignId)
        );
        self::assertSame(1, $claimCount, 'Exactly one claim row must exist after the first dispatch.');
    }

    public function testDoesNotDispatchForACustomerStillWithinTheirOwnInactivityWindow(): void
    {
        $this->createCampaignWithInactiveTrigger(days: 30);
        $this->flushCampaignCache();
        $customerId = $this->createCustomerRegisteredDaysAgo(daysAgo: 5);

        $this->makeCron()->execute();

        $tagManager = self::$objectManager->get(CustomerTagManager::class);
        self::assertSame([], $tagManager->getCustomerIdsWithTagFromSet([$customerId], 'win_back_candidate'));
    }

    public function testASecondRunWithinTheRefireCooldownDoesNotDispatchAgain(): void
    {
        $campaignId = $this->createCampaignWithInactiveTrigger(days: 30);
        $this->flushCampaignCache();
        $customerId = $this->createCustomerRegisteredDaysAgo(daysAgo: 45);

        $cron = $this->makeCron();
        $cron->execute();
        $cron->execute();

        $connection = self::$objectManager->get(ResourceConnection::class)->getConnection();
        $claimTable = self::$objectManager->get(ResourceConnection::class)
            ->getTableName('ordo_customer_inactive_trigger_claim');
        $claimCount = (int) $connection->fetchOne(
            $connection->select()->from($claimTable, 'COUNT(*)')
                ->where('customer_id = ?', $customerId)
                ->where('campaign_id = ?', $campaignId)
        );
        self::assertSame(1, $claimCount, 'A second run inside the cooldown must not add another claim row.');
    }

    /**
     * A campaign scoped to another website (website 0, the admin website - always present, and
     * never a customer's own website) must not reach this website's inactive customers.
     */
    public function testDoesNotDispatchACampaignScopedToAnotherWebsite(): void
    {
        $campaignId = $this->createCampaignWithInactiveTrigger(days: 30);
        $resource = self::$objectManager->get(ResourceConnection::class);
        $resource->getConnection()->insert(
            $resource->getTableName('ordo_campaign_website'),
            ['campaign_id' => $campaignId, 'website_id' => 0]
        );
        $this->flushCampaignCache();
        $customerId = $this->createCustomerRegisteredDaysAgo(daysAgo: 45);

        $this->makeCron()->execute();

        $tagManager = self::$objectManager->get(CustomerTagManager::class);
        self::assertSame([], $tagManager->getCustomerIdsWithTagFromSet([$customerId], 'win_back_candidate'));
    }
}
