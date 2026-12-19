<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\ObjectManagerInterface;
use Ordo\Automation\Model\AdAudience;
use Ordo\Automation\Model\AdAudience\PiiHasher;
use Ordo\Automation\Model\AdAudience\SyncClientPool;
use Ordo\Automation\Model\AdAudienceFactory;
use Ordo\Automation\Model\ConsentChannel;
use Ordo\Automation\Model\ConsentManager;
use Ordo\Automation\Model\CustomerMapBuilder;
use Ordo\Automation\Model\CustomerTagManager;
use Ordo\Automation\Model\ResourceModel\AdAudience as AdAudienceResource;
use Ordo\Automation\Model\ResourceModel\Segment as SegmentResource;
use Ordo\Automation\Model\ResourceModel\Segment\Condition as SegmentConditionResource;
use Ordo\Automation\Model\SegmentConditionFactory;
use Ordo\Automation\Model\SegmentFactory;
use Ordo\Automation\Cron\SyncAdAudiences;
use Ordo\Automation\Test\Integration\Fixture\RecordingSyncClient;
use PHPUnit\Framework\TestCase;

/**
 * Real DI/DB throughout (real Segment + SegmentCondition rows, real SegmentMemberResolver query,
 * real CustomerRepositoryInterface::getById() email resolution, real PiiHasher) — only
 * SyncClientPool's platform client is substituted with RecordingSyncClient below, since the real
 * implementations would otherwise make a live Google Ads/Meta API call. Same "override just the
 * one risky collaborator" pattern CampaignSendSmsActionTest already established.
 *
 * Run from the Magento root: vendor/bin/phpunit --bootstrap app/bootstrap.php
 * vendor/ordo/module-automation/Test/Integration/SyncAdAudiencesTest.php
 */
class SyncAdAudiencesTest extends TestCase
{
    private static ObjectManagerInterface $objectManager;

    private ?int $customerId = null;
    private ?int $segmentId = null;
    private ?int $adAudienceId = null;

    /** @var int[] */
    private array $extraCustomerIds = [];

    public static function setUpBeforeClass(): void
    {
        require_once BP . '/app/bootstrap.php';
        $bootstrap = Bootstrap::create(BP, $_SERVER);
        self::$objectManager = $bootstrap->getObjectManager();
        self::$objectManager->get(\Magento\Framework\App\State::class)->setAreaCode('frontend');
        self::$objectManager->get(\Magento\Framework\Registry::class)->register('isSecureArea', true);
    }

    protected function tearDown(): void
    {
        if ($this->adAudienceId !== null) {
            $adAudienceResource = self::$objectManager->get(AdAudienceResource::class);
            $adAudienceFactory = self::$objectManager->get(AdAudienceFactory::class);
            $adAudience = $adAudienceFactory->create();
            $adAudienceResource->load($adAudience, $this->adAudienceId);
            if ($adAudience->getEntityId()) {
                $adAudienceResource->delete($adAudience);
            }
        }
        if ($this->segmentId !== null) {
            $segmentResource = self::$objectManager->get(SegmentResource::class);
            $segmentFactory = self::$objectManager->get(SegmentFactory::class);
            $segment = $segmentFactory->create();
            $segmentResource->load($segment, $this->segmentId);
            if ($segment->getEntityId()) {
                $segmentResource->delete($segment);
            }
        }
        if ($this->customerId !== null) {
            try {
                self::$objectManager->get(\Magento\Customer\Api\CustomerRepositoryInterface::class)
                    ->deleteById($this->customerId);
            } catch (\Throwable $e) {
                // Best-effort cleanup only.
            }
        }
        if ($this->extraCustomerIds !== []) {
            $resourceConnection = self::$objectManager->get(ResourceConnection::class);
            $connection = $resourceConnection->getConnection();
            foreach (['ordo_customer_tag', 'ordo_customer_consent', 'ordo_customer_consent_log'] as $table) {
                $connection->delete(
                    $resourceConnection->getTableName($table),
                    ['customer_id IN (?)' => $this->extraCustomerIds]
                );
            }
            foreach ($this->extraCustomerIds as $customerId) {
                try {
                    self::$objectManager->get(\Magento\Customer\Api\CustomerRepositoryInterface::class)
                        ->deleteById($customerId);
                } catch (\Throwable $e) {
                    // Best-effort cleanup only.
                }
            }
            $this->extraCustomerIds = [];
        }
    }

    public function testExecuteResolvesRealSegmentMembersHashesAndSyncsThem(): void
    {
        $customerRepository = self::$objectManager->get(\Magento\Customer\Api\CustomerRepositoryInterface::class);
        $customerFactory = self::$objectManager->get(\Magento\Customer\Api\Data\CustomerInterfaceFactory::class);
        $storeManager = self::$objectManager->get(\Magento\Store\Model\StoreManagerInterface::class);

        $email = 'ordo-automation-ad-audience-test-' . uniqid('', true) . '@example.test';
        $customer = $customerFactory->create();
        $customer->setEmail($email);
        $customer->setFirstname('Ad');
        $customer->setLastname('Audience');
        $customer->setWebsiteId((int) $storeManager->getWebsite()->getId());
        $saved = $customerRepository->save($customer);
        $this->customerId = (int) $saved->getId();

        $tag = 'ad-audience-sync-' . uniqid('', true);
        self::$objectManager->get(CustomerTagManager::class)->addTag($this->customerId, $tag);

        $segmentFactory = self::$objectManager->get(SegmentFactory::class);
        $segmentResource = self::$objectManager->get(SegmentResource::class);
        $segment = $segmentFactory->create();
        $segment->setData(['name' => 'Ad audience sync test ' . uniqid('', true), 'enabled' => true]);
        $segmentResource->save($segment);
        $this->segmentId = (int) $segment->getEntityId();

        $conditionFactory = self::$objectManager->get(SegmentConditionFactory::class);
        $conditionResource = self::$objectManager->get(SegmentConditionResource::class);
        $condition = $conditionFactory->create();
        $condition->setSegmentId($this->segmentId);
        $condition->setType('tag');
        $condition->setParamsJson(json_encode(['tags' => [$tag]]));
        $condition->setSortOrder(0);
        $conditionResource->save($condition);

        $adAudienceFactory = self::$objectManager->get(AdAudienceFactory::class);
        $adAudienceResource = self::$objectManager->get(AdAudienceResource::class);
        $adAudience = $adAudienceFactory->create();
        $adAudience->setName('Ad audience sync test');
        $adAudience->setSegmentId($this->segmentId);
        $adAudience->setPlatform(AdAudience::PLATFORM_GOOGLE_ADS);
        $adAudience->setExternalAudienceId('customers/123/userLists/456');
        $adAudience->setEnabled(true);
        $adAudienceResource->save($adAudience);
        $this->adAudienceId = (int) $adAudience->getEntityId();

        $recordingClient = new RecordingSyncClient();
        $syncClientPool = new SyncClientPool(['google_ads' => $recordingClient]);

        /** @var SyncAdAudiences $cron */
        $cron = self::$objectManager->create(SyncAdAudiences::class, [
            'syncClientPool' => $syncClientPool,
        ]);
        $cron->execute();

        $expectedHash = (new PiiHasher())->hashEmail($email);
        self::assertSame('customers/123/userLists/456', $recordingClient->calls[0]['externalAudienceId'] ?? null);
        self::assertSame([$expectedHash], $recordingClient->calls[0]['hashedEmails'] ?? null);

        $adAudienceResource->load($adAudience, $this->adAudienceId);
        self::assertSame(AdAudience::STATUS_SUCCESS, $adAudience->getLastSyncStatus());
        self::assertNotNull($adAudience->getLastSyncedAt());
    }

    /**
     * The sync used to load every segment member as a full customer record just to read the
     * email; it now reads the email straight from the customer table. The payload handed to the
     * ad platform must be byte-for-byte what the old full-record path produced: same members,
     * same emails (mixed case left to PiiHasher, as before), same order, opted-out customers
     * still left out.
     */
    public function testPayloadMatchesWhatTheFullCustomerRecordPathProduced(): void
    {
        $customerRepository = self::$objectManager->get(\Magento\Customer\Api\CustomerRepositoryInterface::class);
        $customerFactory = self::$objectManager->get(\Magento\Customer\Api\Data\CustomerInterfaceFactory::class);
        $storeManager = self::$objectManager->get(\Magento\Store\Model\StoreManagerInterface::class);
        $tagManager = self::$objectManager->get(CustomerTagManager::class);

        $tag = 'ad-audience-payload-' . uniqid('', true);
        foreach (['Mixed.Case', 'lower', 'opted-out', 'another'] as $prefix) {
            $customer = $customerFactory->create();
            $customer->setEmail($prefix . '-ordo-ad-audience-' . uniqid('', true) . '@Example.test');
            $customer->setFirstname('Ad');
            $customer->setLastname('Audience');
            $customer->setWebsiteId((int) $storeManager->getWebsite()->getId());
            $customerId = (int) $customerRepository->save($customer)->getId();
            $this->extraCustomerIds[] = $customerId;
            $tagManager->addTag($customerId, $tag);
        }
        $optedOutId = $this->extraCustomerIds[2];
        self::$objectManager->get(ConsentManager::class)->setConsent($optedOutId, ConsentChannel::Ads, false);

        $segment = self::$objectManager->get(SegmentFactory::class)->create();
        $segment->setData(['name' => 'Ad audience payload test ' . uniqid('', true), 'enabled' => true]);
        self::$objectManager->get(SegmentResource::class)->save($segment);
        $this->segmentId = (int) $segment->getEntityId();

        $condition = self::$objectManager->get(SegmentConditionFactory::class)->create();
        $condition->setSegmentId($this->segmentId);
        $condition->setType('tag');
        $condition->setParamsJson(json_encode(['tags' => [$tag]]));
        $condition->setSortOrder(0);
        self::$objectManager->get(SegmentConditionResource::class)->save($condition);

        $adAudienceResource = self::$objectManager->get(AdAudienceResource::class);
        $adAudience = self::$objectManager->get(AdAudienceFactory::class)->create();
        $adAudience->setName('Ad audience payload test');
        $adAudience->setSegmentId($this->segmentId);
        $adAudience->setPlatform(AdAudience::PLATFORM_GOOGLE_ADS);
        $adAudience->setExternalAudienceId('customers/123/userLists/789');
        $adAudience->setEnabled(true);
        $adAudienceResource->save($adAudience);
        $this->adAudienceId = (int) $adAudience->getEntityId();

        // What the old code sent: full customer records, consented members only, in load order.
        $expectedEmails = [];
        $customerMap = self::$objectManager->create(CustomerMapBuilder::class)->build($this->extraCustomerIds);
        foreach ($customerMap as $customerId => $customer) {
            if ($customerId !== $optedOutId) {
                $expectedEmails[] = (string) $customer->getEmail();
            }
        }
        self::assertCount(3, $expectedEmails);
        $expectedPayload = (new PiiHasher())->hashEmails($expectedEmails);

        $recordingClient = new RecordingSyncClient();
        self::$objectManager->create(SyncAdAudiences::class, [
            'syncClientPool' => new SyncClientPool(['google_ads' => $recordingClient]),
        ])->execute();

        $ourCall = array_values(array_filter(
            $recordingClient->calls,
            static fn (array $call): bool => $call['externalAudienceId'] === 'customers/123/userLists/789'
        ));
        self::assertCount(1, $ourCall);
        self::assertSame($expectedPayload, $ourCall[0]['hashedEmails']);
    }
}
