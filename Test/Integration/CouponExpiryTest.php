<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\CustomerInterfaceFactory;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\CacheInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\ObjectManagerInterface;
use Magento\Framework\Registry;
use Magento\Quote\Model\QuoteFactory;
use Magento\SalesRule\Model\ResourceModel\Rule as RuleResource;
use Magento\SalesRule\Model\Rule;
use Magento\SalesRule\Model\RuleFactory;
use Magento\SalesRule\Model\Utility;
use Magento\Store\Model\StoreManagerInterface;
use Ordo\Automation\Api\Data\CampaignTriggerInterface;
use Ordo\Automation\Cron\SendCouponExpiringReminders;
use Ordo\Automation\Model\CampaignActionFactory;
use Ordo\Automation\Model\CampaignDispatcher;
use Ordo\Automation\Model\CampaignFactory;
use Ordo\Automation\Model\CampaignTriggerFactory;
use Ordo\Automation\Model\CouponGenerator;
use Ordo\Automation\Model\CustomerTagManager;
use Ordo\Automation\Model\Queue\CampaignDispatchConsumer;
use Ordo\Automation\Model\Queue\CampaignDispatchPublisher;
use Ordo\Automation\Model\ResourceModel\Campaign\Action as CampaignActionResource;
use Ordo\Automation\Model\ResourceModel\Campaign\Trigger as CampaignTriggerResource;
use Ordo\Automation\Model\ResourceModel\Campaign as CampaignResource;
use Ordo\Automation\Test\Integration\Fixture\RecordingPublisher;
use PHPUnit\Framework\TestCase;

/**
 * A coupon minted with "valid for N days", with real DI and a real cart price rule: Magento's own
 * rule check accepts it until it expires and refuses it after, and the expiry reminder cron runs
 * a real campaign on coupon_expiring exactly once.
 *
 * Run from the Magento root: vendor/bin/phpunit --bootstrap app/bootstrap.php
 * vendor/michalper/ordo/Test/Integration/CouponExpiryTest.php
 */
class CouponExpiryTest extends TestCase
{
    private static ObjectManagerInterface $objectManager;

    private ?int $ruleId = null;
    private ?int $customerId = null;
    private ?int $campaignId = null;

    public static function setUpBeforeClass(): void
    {
        require_once BP . '/app/bootstrap.php';
        self::$objectManager = Bootstrap::create(BP, $_SERVER)->getObjectManager();
        self::$objectManager->get(State::class)->setAreaCode('adminhtml');
        self::$objectManager->get(Registry::class)->register('isSecureArea', true);
    }

    protected function tearDown(): void
    {
        if ($this->campaignId !== null) {
            $campaign = self::$objectManager->get(CampaignFactory::class)->create();
            $resource = self::$objectManager->get(CampaignResource::class);
            $resource->load($campaign, $this->campaignId);
            $resource->delete($campaign);
            self::$objectManager->get(CacheInterface::class)->clean([CampaignDispatcher::CACHE_TAG]);
        }
        if ($this->ruleId !== null) {
            // Cascades to its coupons, and from them to ordo_coupon_expiry.
            $rule = self::$objectManager->get(RuleFactory::class)->create();
            $resource = self::$objectManager->get(RuleResource::class);
            $resource->load($rule, $this->ruleId);
            $resource->delete($rule);
        }
        if ($this->customerId !== null) {
            self::$objectManager->get(CustomerRepositoryInterface::class)->deleteById($this->customerId);
        }
    }

    public function testTheCouponWorksUntilItExpiresAndNotAfter(): void
    {
        $this->ruleId = $this->createCouponRule();
        $code = self::$objectManager->get(CouponGenerator::class)->generate($this->ruleId, 'ITEST', validDays: 2);

        self::assertTrue($this->ruleAppliesWith($code), 'a coupon inside its validity applies');

        $this->moveExpiry($code, '-1 minute');

        self::assertFalse($this->ruleAppliesWith($code), 'an expired coupon no longer applies');
    }

    public function testTheReminderRunsTheCampaignOnceInsideTheWindow(): void
    {
        $this->ruleId = $this->createCouponRule();
        $this->customerId = $this->createCustomer();
        $tag = 'coupon-expiring-' . uniqid('', true);
        $this->campaignId = $this->createCampaignTaggingWith($tag);
        $code = self::$objectManager->get(CouponGenerator::class)
            ->generate($this->ruleId, 'ITEST', validDays: 10, customerId: $this->customerId);
        $tags = self::$objectManager->get(CustomerTagManager::class);

        $this->runCronAndConsume();
        self::assertFalse($tags->hasTag($this->customerId, $tag), '10 days left is outside the default 3-day window');

        $this->moveCreation($code, '-8 days');
        $this->moveExpiry($code, '+2 days');
        $this->runCronAndConsume();
        self::assertTrue($tags->hasTag($this->customerId, $tag), '2 days left is inside it');

        $tags->removeTag($this->customerId, $tag);
        $this->runCronAndConsume();
        self::assertFalse($tags->hasTag($this->customerId, $tag), 'at most one reminder per coupon');
    }

    public function testACouponValidForLessThanTheReminderPeriodWaitsHalfOfItsTime(): void
    {
        $this->ruleId = $this->createCouponRule();
        $this->customerId = $this->createCustomer();
        $tag = 'coupon-expiring-' . uniqid('', true);
        $this->campaignId = $this->createCampaignTaggingWith($tag);
        $code = self::$objectManager->get(CouponGenerator::class)
            ->generate($this->ruleId, 'ITEST', validDays: 2, customerId: $this->customerId);
        $tags = self::$objectManager->get(CustomerTagManager::class);

        $this->runCronAndConsume();
        self::assertFalse($tags->hasTag($this->customerId, $tag), 'the customer has only just got it');

        $this->moveCreation($code, '-25 hours');
        $this->moveExpiry($code, '+23 hours');
        $this->runCronAndConsume();
        self::assertTrue($tags->hasTag($this->customerId, $tag), 'less than half of the time is left');
    }

    private function moveCreation(string $code, string $relative): void
    {
        $resource = self::$objectManager->get(ResourceConnection::class);
        $resource->getConnection()->update(
            $resource->getTableName('salesrule_coupon'),
            ['created_at' => gmdate('Y-m-d H:i:s', (int) strtotime($relative))],
            ['code = ?' => $code]
        );
    }

    private function ruleAppliesWith(string $code): bool
    {
        $rule = self::$objectManager->get(RuleFactory::class)->create();
        self::$objectManager->get(RuleResource::class)->load($rule, $this->ruleId);
        $quote = self::$objectManager->get(QuoteFactory::class)->create();
        $quote->setCouponCode($code);

        // A fresh Utility: Magento remembers a rule's verdict per address.
        return self::$objectManager->create(Utility::class)->canProcessRule($rule, $quote->getShippingAddress());
    }

    private function moveExpiry(string $code, string $relative): void
    {
        $resource = self::$objectManager->get(ResourceConnection::class);
        $connection = $resource->getConnection();
        $couponId = $connection->fetchOne(
            $connection->select()->from($resource->getTableName('salesrule_coupon'), ['coupon_id'])->where('code = ?', $code)
        );
        $connection->update(
            $resource->getTableName('ordo_coupon_expiry'),
            ['expires_at' => gmdate('Y-m-d H:i:s', (int) strtotime($relative))],
            ['coupon_id = ?' => (int) $couponId]
        );
        // The shared lookup remembers each code's date for the rest of the "request".
        $this->resetSharedExpiryCache();
    }

    private function resetSharedExpiryCache(): void
    {
        $expiry = self::$objectManager->get(\Ordo\Automation\Model\Coupon\OrdoCouponExpiry::class);
        (new \ReflectionProperty($expiry, 'expiresAtByCode'))->setValue($expiry, []);
    }

    private function createCouponRule(): int
    {
        $rule = self::$objectManager->get(RuleFactory::class)->create();
        $rule->setData([
            'name' => 'Ordo coupon expiry test ' . uniqid('', true),
            'is_active' => 1,
            'website_ids' => [(int) self::$objectManager->get(StoreManagerInterface::class)->getWebsite()->getId()],
            'customer_group_ids' => [0, 1],
            'coupon_type' => Rule::COUPON_TYPE_SPECIFIC,
            'use_auto_generation' => 1,
            'simple_action' => Rule::BY_PERCENT_ACTION,
            'discount_amount' => 10,
        ]);
        self::$objectManager->get(RuleResource::class)->save($rule);

        return (int) $rule->getId();
    }

    private function createCustomer(): int
    {
        $customer = self::$objectManager->get(CustomerInterfaceFactory::class)->create();
        $customer->setEmail('ordo-coupon-expiry-test-' . uniqid('', true) . '@example.test');
        $customer->setFirstname('Coupon');
        $customer->setLastname('Expiry');
        $customer->setWebsiteId((int) self::$objectManager->get(StoreManagerInterface::class)->getWebsite()->getId());

        return (int) self::$objectManager->get(CustomerRepositoryInterface::class)->save($customer)->getId();
    }

    private function createCampaignTaggingWith(string $tag): int
    {
        $campaign = self::$objectManager->get(CampaignFactory::class)->create();
        $campaign->setName('Ordo coupon expiring test ' . uniqid('', true));
        $campaign->setEnabled(true);
        self::$objectManager->get(CampaignResource::class)->save($campaign);
        $campaignId = (int) $campaign->getEntityId();

        $trigger = self::$objectManager->get(CampaignTriggerFactory::class)->create();
        $trigger->setData(['campaign_id' => $campaignId, 'trigger_event' => CampaignTriggerInterface::TRIGGER_COUPON_EXPIRING]);
        self::$objectManager->get(CampaignTriggerResource::class)->save($trigger);

        $action = self::$objectManager->get(CampaignActionFactory::class)->create();
        $action->setData([
            'campaign_id' => $campaignId,
            'type' => 'add_tag',
            'params' => json_encode(['tags' => [$tag]]),
            'sort_order' => 0,
        ]);
        self::$objectManager->get(CampaignActionResource::class)->save($action);
        self::$objectManager->get(CacheInterface::class)->clean([CampaignDispatcher::CACHE_TAG]);

        return $campaignId;
    }

    /**
     * The cron queues the trigger on the bulk queue; the message is consumed right here, by the
     * real consumer, instead of going through the queue tables.
     */
    private function runCronAndConsume(): void
    {
        $queue = new RecordingPublisher();
        self::$objectManager->create(SendCouponExpiringReminders::class, [
            'publisher' => self::$objectManager->create(CampaignDispatchPublisher::class, ['publisher' => $queue]),
        ])->execute();

        foreach ($queue->published as $message) {
            self::assertSame(CampaignDispatchPublisher::BULK_TOPIC, $message['topic']);
            self::$objectManager->get(CampaignDispatchConsumer::class)->executeBulk($message['body']);
        }
    }
}
