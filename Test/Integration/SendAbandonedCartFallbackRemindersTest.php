<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Catalog\Api\Data\ProductInterfaceFactory;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\CustomerInterfaceFactory;
use Magento\Customer\Model\CustomerRegistry;
use Magento\Directory\Model\CurrencyFactory;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\MutableScopeConfig;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\ObjectManagerInterface;
use Magento\Framework\Registry;
use Magento\Quote\Api\CartManagementInterface;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use Ordo\Automation\Cron\SendAbandonedCartFallbackReminders;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\AbandonedCart\CartRestoreToken;
use Ordo\Automation\Model\Campaign\Action\SendSms;
use Ordo\Automation\Model\Campaign\Action\SendWhatsApp;
use Ordo\Automation\Model\ConsentChannel;
use Ordo\Automation\Model\ConsentManager;
use Ordo\Automation\Model\ConsentTopic;
use Ordo\Automation\Setup\Patch\Data\AddCustomerSmsPhoneAttribute;
use Ordo\Automation\Test\Integration\Fixture\RecordingTwilioSmsSender;
use PHPUnit\Framework\TestCase;

/**
 * Closes SCENARIOS.md §11's remaining gap: Cron\SendAbandonedCartFallbackReminders was unit-
 * tested only, never proven against a real ordo_abandoned_cart_reminder_log row and a real
 * ordo_message_log_event "opened" row. Real DI/DB throughout except the one risky collaborator
 * every SendSms/SendWhatsApp integration test already substitutes (a fake SmsSenderInterface
 * instead of a real Twilio API call, same pattern as CampaignSendSmsActionTest) - everything else
 * (CustomerRepositoryInterface, a real quote/cart, Helper\Config reading real store config) is
 * real.
 *
 * No transactional rollback (see magento-integration-test-lite) - tearDown()/
 * tearDownAfterClass() delete the customer, product, quote, and log rows this test created.
 *
 * Run from the Magento root: vendor/bin/phpunit --bootstrap app/bootstrap.php
 * vendor/michalper/ordo/Test/Integration/SendAbandonedCartFallbackRemindersTest.php
 */
class SendAbandonedCartFallbackRemindersTest extends TestCase
{
    private const string SKU = 'ordo-fallback-test-product';

    private static ObjectManagerInterface $objectManager;

    private ?int $customerId = null;
    private ?int $quoteId = null;

    /** @var int[] */
    private array $messageLogIds = [];

    /** @var int[] */
    private array $reminderLogIds = [];

    public static function setUpBeforeClass(): void
    {
        require_once BP . '/app/bootstrap.php';
        $bootstrap = Bootstrap::create(BP, $_SERVER);
        self::$objectManager = $bootstrap->getObjectManager();
        self::$objectManager->get(State::class)->setAreaCode('frontend');
        self::$objectManager->get(Registry::class)->register('isSecureArea', true);

        self::createSimpleProduct();
    }

    public static function tearDownAfterClass(): void
    {
        try {
            self::$objectManager->get(ProductRepositoryInterface::class)->deleteById(self::SKU);
        } catch (\Throwable $e) {
            // Best-effort cleanup only.
        }
    }

    protected function tearDown(): void
    {
        $connection = self::$objectManager->get(ResourceConnection::class)->getConnection();
        $reminderLogTable = self::$objectManager->get(ResourceConnection::class)
            ->getTableName('ordo_abandoned_cart_reminder_log');
        $messageLogTable = self::$objectManager->get(ResourceConnection::class)->getTableName('ordo_message_log');

        foreach ($this->reminderLogIds as $id) {
            $connection->delete($reminderLogTable, ['entity_id = ?' => $id]);
        }
        $this->reminderLogIds = [];

        foreach ($this->messageLogIds as $id) {
            $connection->delete($messageLogTable, ['entity_id = ?' => $id]);
        }
        $this->messageLogIds = [];

        if ($this->quoteId !== null) {
            try {
                self::$objectManager->get(CartRepositoryInterface::class)->deleteById($this->quoteId);
            } catch (\Throwable $e) {
                // Best-effort cleanup only.
            }
            $this->quoteId = null;
        }

        if ($this->customerId !== null) {
            try {
                self::$objectManager->get(CustomerRepositoryInterface::class)->deleteById($this->customerId);
            } catch (\Throwable $e) {
                // Best-effort cleanup only.
            }
            $this->customerId = null;
        }
    }

    public function testFallsBackToSmsForAnUnopenedReminderPastTheDelay(): void
    {
        $this->createCustomerWithSmsPhone();
        $this->createCartForCustomer();
        $messageLogId = $this->insertMessageLog();
        $reminderLogId = $this->insertReminderLog($messageLogId, sentHoursAgo: 2);

        $recordingSender = self::$objectManager->create(RecordingTwilioSmsSender::class);
        $this->runCron($recordingSender);

        self::assertCount(1, $recordingSender->calls, 'An unopened reminder past the delay must fall back.');
        self::assertSame('+15551234567', $recordingSender->calls[0]['toPhone']);
        $quote = self::$objectManager->get(CartRepositoryInterface::class)->get((int) $this->quoteId);
        $price = self::$objectManager->get(CurrencyFactory::class)->create()
            ->load((string) $quote->getQuoteCurrencyCode())
            ->formatTxt((float) $quote->getSubtotal());
        self::assertMatchesRegularExpression(
            '~^You left something in your cart \(' . preg_quote($price, '~') . '\)\. Complete your order: http\S+$~',
            $recordingSender->calls[0]['message']
        );
        self::assertSame(1, preg_match('~\?token=(\S+)$~', $recordingSender->calls[0]['message'], $link));
        self::assertSame(
            $this->quoteId,
            self::$objectManager->get(CartRestoreToken::class)->resolve(urldecode($link[1]))
        );

        self::assertNotNull(
            $this->loadFallbackSentAt($reminderLogId),
            'The reminder log row must be claimed (fallback_sent_at set) once attempted.'
        );
    }

    public function testDoesNotFallBackWhenTheReminderWasAlreadyOpened(): void
    {
        $this->createCustomerWithSmsPhone();
        $this->createCartForCustomer();
        $messageLogId = $this->insertMessageLog();
        $reminderLogId = $this->insertReminderLog($messageLogId, sentHoursAgo: 2);
        $this->insertOpenedEvent($messageLogId);

        $recordingSender = self::$objectManager->create(RecordingTwilioSmsSender::class);
        $this->runCron($recordingSender);

        self::assertSame([], $recordingSender->calls, 'An already-opened reminder must never fall back.');
        self::assertNull(
            $this->loadFallbackSentAt($reminderLogId),
            'An opened reminder was never "due" in the first place - never claimed.'
        );
    }

    public function testDoesNotFallBackTwiceOnceAlreadyClaimed(): void
    {
        $this->createCustomerWithSmsPhone();
        $this->createCartForCustomer();
        $messageLogId = $this->insertMessageLog();
        $reminderLogId = $this->insertReminderLog($messageLogId, sentHoursAgo: 2);

        $firstSender = self::$objectManager->create(RecordingTwilioSmsSender::class);
        $this->runCron($firstSender);
        self::assertCount(1, $firstSender->calls);

        $secondSender = self::$objectManager->create(RecordingTwilioSmsSender::class);
        $this->runCron($secondSender);
        self::assertSame([], $secondSender->calls, 'A reminder already claimed must never be attempted again.');
    }

    public function testDoesNotFallBackBeforeTheConfiguredDelayHasPassed(): void
    {
        $this->createCustomerWithSmsPhone();
        $this->createCartForCustomer();
        $messageLogId = $this->insertMessageLog();
        // Sent 30 minutes ago - well inside the 1-hour delay this test configures.
        $reminderLogId = $this->insertReminderLog($messageLogId, sentMinutesAgo: 30);

        $recordingSender = self::$objectManager->create(RecordingTwilioSmsSender::class);
        $this->runCron($recordingSender);

        self::assertSame([], $recordingSender->calls, 'A too-recent reminder is not due yet.');
        self::assertNull($this->loadFallbackSentAt($reminderLogId));
    }

    public function testDoesNotFallBackForAReminderLongPastItsDueTime(): void
    {
        $this->createCustomerWithSmsPhone();
        $this->createCartForCustomer();
        $messageLogId = $this->insertMessageLog();
        // Sent 60 hours ago: due 59 hours ago, past the 48-hour late window - e.g. a reminder
        // from before the fallback was switched on.
        $reminderLogId = $this->insertReminderLog($messageLogId, sentHoursAgo: 60);

        $recordingSender = self::$objectManager->create(RecordingTwilioSmsSender::class);
        $this->runCron($recordingSender);

        self::assertSame([], $recordingSender->calls, 'A reminder far past its due time gets no fallback.');
        self::assertNull($this->loadFallbackSentAt($reminderLogId));
    }

    public function testDoesNotFallBackOnceTheCartHasBeenOrdered(): void
    {
        $this->createCustomerWithSmsPhone();
        $this->createCartForCustomer();
        $messageLogId = $this->insertMessageLog();
        $reminderLogId = $this->insertReminderLog($messageLogId, sentHoursAgo: 2);
        $this->markCartAsOrdered();

        $recordingSender = self::$objectManager->create(RecordingTwilioSmsSender::class);
        $this->runCron($recordingSender);

        self::assertSame([], $recordingSender->calls, 'A customer who already ordered must not get "complete your order".');
        self::assertNull(
            $this->loadFallbackSentAt($reminderLogId),
            'An ordered cart was never due - never claimed.'
        );
    }

    // --- fixture builders ------------------------------------------------------------------

    private static function createSimpleProduct(): void
    {
        $storeManager = self::$objectManager->get(StoreManagerInterface::class);

        $product = self::$objectManager->get(ProductInterfaceFactory::class)->create();
        $product->setTypeId(\Magento\Catalog\Model\Product\Type::TYPE_SIMPLE);
        $product->setAttributeSetId(4);
        $product->setSku(self::SKU);
        $product->setName('Ordo Abandoned Cart Fallback Test Product');
        $product->setPrice(42.0);
        $product->setWebsiteIds([(int) $storeManager->getWebsite()->getId()]);
        $product->setStatus(\Magento\Catalog\Model\Product\Attribute\Source\Status::STATUS_ENABLED);
        $product->setVisibility(\Magento\Catalog\Model\Product\Visibility::VISIBILITY_BOTH);
        $product->setStockData(['use_config_manage_stock' => 1, 'qty' => 100, 'is_in_stock' => 1]);

        self::$objectManager->get(ProductRepositoryInterface::class)->save($product);
    }

    private function createCustomerWithSmsPhone(): void
    {
        $customerRepository = self::$objectManager->get(CustomerRepositoryInterface::class);
        $customerFactory = self::$objectManager->get(CustomerInterfaceFactory::class);
        $storeManager = self::$objectManager->get(StoreManagerInterface::class);

        $email = 'ordo-fallback-test-' . uniqid('', true) . '@example.test';
        $customer = $customerFactory->create();
        $customer->setEmail($email);
        $customer->setFirstname('Fallback');
        $customer->setLastname('Test');
        $customer->setWebsiteId((int) $storeManager->getWebsite()->getId());
        $saved = $customerRepository->save($customer);
        $this->customerId = (int) $saved->getId();

        // See CampaignSendSmsActionTest's own comment: a custom attribute set before the FIRST
        // save is silently dropped - set it on the already-created customer instead.
        $saved->setCustomAttribute(AddCustomerSmsPhoneAttribute::ATTRIBUTE_CODE, '+15551234567');
        $customerRepository->save($saved);
        self::$objectManager->get(CustomerRegistry::class)->remove($this->customerId);

        // SendSms::execute() below is called with no 'topic' param, so it defaults to
        // ConsentTopic::Promotional, which (per ADR 0027) requires an explicit opt-in - see the
        // same note in CampaignSendSmsActionTest.
        self::$objectManager->get(ConsentManager::class)
            ->setTopicConsent($this->customerId, ConsentChannel::Sms, ConsentTopic::Promotional, true, 'test-fixture');
    }

    private function createCartForCustomer(): void
    {
        $cartManagement = self::$objectManager->get(CartManagementInterface::class);
        $quoteId = (int) $cartManagement->createEmptyCartForCustomer($this->customerId);

        $cartRepository = self::$objectManager->get(CartRepositoryInterface::class);
        $quote = $cartRepository->get($quoteId);
        $product = self::$objectManager->get(ProductRepositoryInterface::class)->get(self::SKU);
        $quote->addProduct($product, 1);
        $quote->collectTotals();
        $cartRepository->save($quote);

        $this->quoteId = $quoteId;
    }

    /**
     * Placing an order deactivates its quote (QuoteManagement::submit()), which is what tells an
     * abandoned cart apart from a converted one.
     */
    private function markCartAsOrdered(): void
    {
        $cartRepository = self::$objectManager->get(CartRepositoryInterface::class);
        $quote = $cartRepository->get((int) $this->quoteId);
        $quote->setIsActive(false);
        $cartRepository->save($quote);
    }

    private function insertMessageLog(): int
    {
        $connection = self::$objectManager->get(ResourceConnection::class)->getConnection();
        $table = self::$objectManager->get(ResourceConnection::class)->getTableName('ordo_message_log');

        $connection->insert($table, [
            'channel' => 'email',
            'to_address' => 'ordo-fallback-test-' . uniqid('', true) . '@example.test',
            'status' => 'sent',
            'customer_id' => $this->customerId,
        ]);
        $messageLogId = (int) $connection->lastInsertId($table);
        $this->messageLogIds[] = $messageLogId;

        return $messageLogId;
    }

    private function insertReminderLog(int $messageLogId, ?int $sentHoursAgo = null, ?int $sentMinutesAgo = null): int
    {
        $connection = self::$objectManager->get(ResourceConnection::class)->getConnection();
        $table = self::$objectManager->get(ResourceConnection::class)
            ->getTableName('ordo_abandoned_cart_reminder_log');

        $secondsAgo = $sentHoursAgo !== null ? $sentHoursAgo * 3600 : ($sentMinutesAgo ?? 0) * 60;
        $connection->insert($table, [
            'quote_id' => $this->quoteId,
            'sent_at' => date('Y-m-d H:i:s', time() - $secondsAgo),
            'message_log_id' => $messageLogId,
        ]);
        $reminderLogId = (int) $connection->lastInsertId($table);
        $this->reminderLogIds[] = $reminderLogId;

        return $reminderLogId;
    }

    private function insertOpenedEvent(int $messageLogId): void
    {
        $connection = self::$objectManager->get(ResourceConnection::class)->getConnection();
        $table = self::$objectManager->get(ResourceConnection::class)->getTableName('ordo_message_log_event');

        $connection->insert($table, [
            'message_log_id' => $messageLogId,
            'event_type' => 'opened',
        ]);
    }

    private function loadFallbackSentAt(int $reminderLogId): ?string
    {
        $connection = self::$objectManager->get(ResourceConnection::class)->getConnection();
        $table = self::$objectManager->get(ResourceConnection::class)
            ->getTableName('ordo_abandoned_cart_reminder_log');

        $value = $connection->fetchOne(
            $connection->select()->from($table, 'fallback_sent_at')->where('entity_id = ?', $reminderLogId)
        );

        return $value !== false && $value !== null ? (string) $value : null;
    }

    private function runCron(RecordingTwilioSmsSender $recordingSender): void
    {
        $storeId = (int) self::$objectManager->get(\Magento\Store\Model\StoreManagerInterface::class)
            ->getStore()->getId();

        $cronScopeConfig = self::$objectManager->create(MutableScopeConfig::class);
        $cronScopeConfig->setValue(
            'ordo_automation/abandoned_cart/fallback_enabled',
            1,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
        $cronScopeConfig->setValue(
            'ordo_automation/abandoned_cart/fallback_delay_hours',
            1,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
        $cronScopeConfig->setValue(
            'ordo_automation/abandoned_cart/fallback_channel',
            'sms',
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
        $cronConfig = self::$objectManager->create(Config::class, ['scopeConfig' => $cronScopeConfig]);

        // Scoped to the real default store's own id, not left scope-code-less - SendSms now
        // resolves the actual customer's store (CustomerStoreResolver) instead of the ambient
        // ScopeInterface::SCOPE_STORE default, so this must be set under the SAME store id the
        // test customer resolves to, or isSmsEnabled($storeId) looks this up under a scope code
        // that was never set - see CampaignSendSmsActionTest's identical fix.
        $smsScopeConfig = self::$objectManager->create(MutableScopeConfig::class);
        $smsScopeConfig->setValue('ordo_channels/sms/enabled', 1, ScopeInterface::SCOPE_STORE, $storeId);
        $smsConfig = self::$objectManager->create(Config::class, ['scopeConfig' => $smsScopeConfig]);

        $sendSms = self::$objectManager->create(SendSms::class, [
            'smsSender' => $recordingSender,
            'config' => $smsConfig,
        ]);

        $cron = self::$objectManager->create(SendAbandonedCartFallbackReminders::class, [
            'config' => $cronConfig,
            'sendSms' => $sendSms,
            'sendWhatsApp' => self::$objectManager->get(SendWhatsApp::class),
        ]);
        $cron->execute();
    }
}
