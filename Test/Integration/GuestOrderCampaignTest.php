<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\MutableScopeConfig;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\ObjectManagerInterface;
use Magento\Newsletter\Model\Subscriber;
use Magento\Newsletter\Model\SubscriberFactory;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment;
use Magento\Store\Model\ScopeInterface;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\Campaign\Action\SendEmail;
use Ordo\Automation\Model\Campaign\FrequencyCapManager;
use Ordo\Automation\Model\Campaign\OrderContext;
use Ordo\Automation\Model\Email\GuestUnsubscribe;
use Ordo\Automation\Test\Integration\Fixture\RecordingTransportBuilder;
use PHPUnit\Framework\TestCase;

/**
 * From a real order placed without an account to the email about it, and back through its
 * unsubscribe link. Real order, newsletter list and message log, rolled back; only the email
 * itself is recorded instead of sent.
 *
 * Run from the Magento root: vendor/bin/phpunit --bootstrap app/bootstrap.php
 * vendor/michalper/ordo/Test/Integration/GuestOrderCampaignTest.php
 */
class GuestOrderCampaignTest extends TestCase
{
    private const array MARKETING = ['template' => 'ordo_campaign_generic', 'message' => 'Thank you'];
    private const array ACCOUNT_UPDATE = self::MARKETING + ['topic' => 'account_updates'];

    private static ObjectManagerInterface $objectManager;

    private AdapterInterface $connection;
    private Order $order;

    public static function setUpBeforeClass(): void
    {
        require_once BP . '/app/bootstrap.php';
        self::$objectManager = Bootstrap::create(BP, $_SERVER)->getObjectManager();
        self::$objectManager->get(State::class)->setAreaCode('adminhtml');
    }

    protected function setUp(): void
    {
        $this->connection = self::$objectManager->get(ResourceConnection::class)->getConnection();
        $this->connection->beginTransaction();

        $this->order = self::$objectManager->create(Order::class);
        $this->order->setIncrementId('GUEST' . random_int(100000, 999999))
            ->setStoreId(1)
            ->setCustomerIsGuest(1)
            ->setCustomerEmail(uniqid('guest-', true) . '@example.test')
            ->setCustomerFirstname('Ola')
            ->setBaseGrandTotal(10);
        // Not chained: setPayment() returns the payment.
        $this->order->setPayment(self::$objectManager->create(Payment::class)->setMethod('checkmo'));
        $this->order->save();
    }

    protected function tearDown(): void
    {
        $this->connection->rollBack();
    }

    public function testAGuestOrderStartsCampaignsOnlyWhereTheStoreAllowsIt(): void
    {
        self::assertNull($this->context(false));

        $context = $this->context(true);
        self::assertSame((int) $this->order->getId(), $context['order_id'] ?? null);
        self::assertStringNotContainsString((string) $this->order->getCustomerEmail(), (string) json_encode($context));
    }

    public function testMarketingNeedsANewsletterSubscription(): void
    {
        self::assertNull($this->send(self::MARKETING));
        self::assertSame('Ola', $this->send(self::ACCOUNT_UPDATE)['customer_name'] ?? null);

        $this->subscribe();
        self::assertNotNull($this->send(self::MARKETING));
    }

    public function testTheLinkInTheEmailStopsFurtherOnes(): void
    {
        $url = $this->send(self::ACCOUNT_UPDATE)['unsubscribe_url'] ?? '';
        self::assertIsString($url);
        self::assertStringNotContainsString('@', $url);

        self::assertTrue(self::$objectManager->create(GuestUnsubscribe::class)->unsubscribe(basename($url)));

        self::assertNull($this->send(self::ACCOUNT_UPDATE));
        self::assertNull($this->send(self::MARKETING));
        $entry = self::$objectManager->get(SubscriberFactory::class)->create()
            ->loadBySubscriberEmail((string) $this->order->getCustomerEmail(), 1);
        self::assertSame(Subscriber::STATUS_UNSUBSCRIBED, (int) $entry->getStatus());
    }

    public function testMessagesToTheSameAddressAreCounted(): void
    {
        $settings = self::$objectManager->create(MutableScopeConfig::class);
        foreach (['enabled' => 1, 'max_messages' => 1, 'window_hours' => 24] as $field => $value) {
            $settings->setValue('ordo_channels/frequency_cap/' . $field, $value, ScopeInterface::SCOPE_STORE, '1');
        }
        $cap = self::$objectManager->create(FrequencyCapManager::class, [
            'config' => self::$objectManager->create(Config::class, ['scopeConfig' => $settings]),
        ]);
        $email = (string) $this->order->getCustomerEmail();

        self::assertTrue($cap->hasCapacityForAddress($email, 1));
        $this->send(self::ACCOUNT_UPDATE);
        self::assertFalse($cap->hasCapacityForAddress($email, 1));
        self::assertTrue($cap->hasCapacityForAddress('other-' . $email, 1));
    }

    /**
     * @return array<string, mixed>|null
     */
    private function context(bool $guestsAllowed): ?array
    {
        $settings = self::$objectManager->create(MutableScopeConfig::class);
        $settings->setValue(
            'ordo_automation/guest_campaigns/enabled',
            (int) $guestsAllowed,
            ScopeInterface::SCOPE_STORE,
            '1'
        );

        return self::$objectManager->create(OrderContext::class, [
            'config' => self::$objectManager->create(Config::class, ['scopeConfig' => $settings]),
        ])->forOrder($this->order);
    }

    /**
     * @param array<string, string> $params
     * @return array<string, mixed>|null the variables of the email, null when none was sent
     */
    private function send(array $params): ?array
    {
        $recording = self::$objectManager->create(RecordingTransportBuilder::class);
        $action = self::$objectManager->create(SendEmail::class, ['transportBuilder' => $recording]);
        $context = (array) $this->context(true);
        $action->execute($context, $params);
        if (!isset($recording->calls['to'])) {
            return null;
        }

        self::assertSame($this->order->getCustomerEmail(), $recording->calls['to'][0][0]);

        return $recording->calls['templateVars'];
    }

    private function subscribe(): void
    {
        $subscriber = self::$objectManager->get(SubscriberFactory::class)->create();
        $subscriber->setEmail((string) $this->order->getCustomerEmail());
        $subscriber->setStoreId(1);
        $subscriber->setStatus(Subscriber::STATUS_SUBSCRIBED);
        $subscriber->save();
    }
}
