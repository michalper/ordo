<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Framework\App\Bootstrap;
use Magento\Framework\ObjectManagerInterface;
use Ordo\Automation\Model\Campaign\Action\SendEmail;
use Ordo\Automation\Model\ConsentChannel;
use Ordo\Automation\Model\ConsentManager;
use Ordo\Automation\Model\ConsentTopic;
use Ordo\Automation\Test\Integration\Fixture\RecordingTransportBuilder;
use PHPUnit\Framework\TestCase;

/**
 * SendEmail is the one action type that can't be exercised through the full, real dispatch
 * path in CampaignDispatchScenarioTest without either sending a real email or requiring a
 * real, registered email template — following magento-integration-test-lite's "override just
 * the one risky collaborator" pattern: every real dependency (CustomerRepositoryInterface,
 * StoreManagerInterface, translation state) comes from real DI, only the tail end of
 * TransportBuilder::getTransport() (the actual template render + mail transport) is replaced
 * with a spy, since that's the only part that would otherwise hit real infrastructure.
 *
 * Run from the Magento root: vendor/bin/phpunit --bootstrap app/bootstrap.php
 * vendor/ordo/module-automation/Test/Integration/CampaignSendEmailActionTest.php
 */
class CampaignSendEmailActionTest extends TestCase
{
    private static ObjectManagerInterface $objectManager;

    private ?int $customerId = null;

    public static function setUpBeforeClass(): void
    {
        require_once BP . '/app/bootstrap.php';
        $bootstrap = Bootstrap::create(BP, $_SERVER);
        self::$objectManager = $bootstrap->getObjectManager();
        self::$objectManager->get(\Magento\Framework\App\State::class)->setAreaCode('frontend');
        // See CampaignDispatchScenarioTest::setUpBeforeClass() — required for customer cleanup.
        self::$objectManager->get(\Magento\Framework\Registry::class)->register('isSecureArea', true);
    }

    protected function tearDown(): void
    {
        if ($this->customerId !== null) {
            try {
                self::$objectManager->get(\Magento\Customer\Api\CustomerRepositoryInterface::class)
                    ->deleteById($this->customerId);
            } catch (\Throwable $e) {
                // Best-effort cleanup only.
            }
            $this->customerId = null;
        }
    }

    public function testExecuteBuildsATransportAddressedToTheRealCustomerWithTemplateVarsFromContext(): void
    {
        $customerRepository = self::$objectManager->get(\Magento\Customer\Api\CustomerRepositoryInterface::class);
        $customerFactory = self::$objectManager->get(\Magento\Customer\Api\Data\CustomerInterfaceFactory::class);
        $storeManager = self::$objectManager->get(\Magento\Store\Model\StoreManagerInterface::class);

        $email = 'ordo-automation-send-email-test-' . uniqid('', true) . '@example.test';
        $customer = $customerFactory->create();
        $customer->setEmail($email);
        $customer->setFirstname('Recording');
        $customer->setLastname('Transport');
        $customer->setWebsiteId((int) $storeManager->getWebsite()->getId());
        $saved = $customerRepository->save($customer);
        $this->customerId = (int) $saved->getId();

        // No explicit 'topic' param below, so this send defaults to ConsentTopic::Promotional,
        // which (per ADR 0027) requires an explicit opt-in - a freshly created customer has no
        // ordo_customer_consent_topic row at all otherwise, and the send would be silently
        // skipped before this test ever reaches TransportBuilder.
        self::$objectManager->get(ConsentManager::class)
            ->setTopicConsent($this->customerId, ConsentChannel::Email, ConsentTopic::Promotional, true, 'test-fixture');

        $recordingBuilder = self::$objectManager->create(RecordingTransportBuilder::class);

        /** @var SendEmail $action */
        $action = self::$objectManager->create(SendEmail::class, [
            'transportBuilder' => $recordingBuilder,
        ]);

        $context = ['customer_id' => $this->customerId, 'coupon_code' => 'RECORD-1234'];
        $action->execute($context, ['template' => 'ordo_campaign_generic', 'message' => 'hello']);

        self::assertSame('ordo_campaign_generic', $recordingBuilder->calls['templateIdentifier'] ?? null);
        self::assertNotEmpty($recordingBuilder->calls['to'] ?? []);
        self::assertSame($email, $recordingBuilder->calls['to'][0][0]);
        self::assertSame('RECORD-1234', $recordingBuilder->calls['templateVars']['coupon_code'] ?? null);
        self::assertTrue($recordingBuilder->recordedTransport->sent ?? false, 'sendMessage() must have been called on the transport');
    }

    /**
     * Email switched off for the customer's own, non-default store view: no send. The action
     * runs in the queue consumer/cron, where the ambient store is the default one, so it used to
     * read the default store's toggle (still on) and send anyway. The store view is created here
     * because a fresh install has only the default one.
     */
    public function testExecuteDoesNotSendWhenEmailIsSwitchedOffForTheCustomersStoreView(): void
    {
        $customerRepository = self::$objectManager->get(\Magento\Customer\Api\CustomerRepositoryInterface::class);
        $customerFactory = self::$objectManager->get(\Magento\Customer\Api\Data\CustomerInterfaceFactory::class);
        $storeManager = self::$objectManager->get(\Magento\Store\Model\StoreManagerInterface::class);
        $configWriter = self::$objectManager->get(\Magento\Framework\App\Config\Storage\WriterInterface::class);
        $reinitableConfig = self::$objectManager->get(\Magento\Framework\App\Config\ReinitableConfigInterface::class);
        $defaultStore = $storeManager->getDefaultStoreView();
        $store = self::$objectManager->create(\Magento\Store\Model\Store::class);
        $store->setCode('ordo_email_toggle_' . substr(md5(uniqid('', true)), 0, 8));
        $store->setName('Ordo email toggle test');
        $store->setWebsiteId((int) $defaultStore->getWebsiteId());
        $store->setGroupId((int) $defaultStore->getStoreGroupId());
        $store->setIsActive(1);
        $store->save();
        $storeManager->reinitStores();
        $storeId = (int) $store->getId();

        $customer = $customerFactory->create();
        $customer->setEmail('ordo-automation-send-email-store-off-' . uniqid('', true) . '@example.test');
        $customer->setFirstname('Store');
        $customer->setLastname('Toggle');
        $customer->setWebsiteId((int) $defaultStore->getWebsiteId());
        $customer->setStoreId($storeId);
        $this->customerId = (int) $customerRepository->save($customer)->getId();
        self::$objectManager->get(ConsentManager::class)
            ->setTopicConsent($this->customerId, ConsentChannel::Email, ConsentTopic::Promotional, true, 'test-fixture');

        $configWriter->save('ordo_channels/email/enabled', 0, \Magento\Store\Model\ScopeInterface::SCOPE_STORES, $storeId);
        $reinitableConfig->reinit();
        try {
            $recordingBuilder = self::$objectManager->create(RecordingTransportBuilder::class);
            /** @var SendEmail $action */
            $action = self::$objectManager->create(SendEmail::class, ['transportBuilder' => $recordingBuilder]);

            $context = ['customer_id' => $this->customerId];
            $action->execute($context, ['template' => 'ordo_campaign_generic']);

            self::assertArrayNotHasKey('templateIdentifier', $recordingBuilder->calls);
        } finally {
            $configWriter->delete('ordo_channels/email/enabled', \Magento\Store\Model\ScopeInterface::SCOPE_STORES, $storeId);
            $reinitableConfig->reinit();
            $store->delete();
            $storeManager->reinitStores();
        }
    }

    public function testExecuteDoesNothingWhenCustomerIdMissingFromContext(): void
    {
        $recordingBuilder = self::$objectManager->create(RecordingTransportBuilder::class);

        /** @var SendEmail $action */
        $action = self::$objectManager->create(SendEmail::class, [
            'transportBuilder' => $recordingBuilder,
        ]);

        $context = [];
        $action->execute($context, ['template' => 'ordo_campaign_generic']);

        self::assertArrayNotHasKey('templateIdentifier', $recordingBuilder->calls);
    }
}
