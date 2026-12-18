<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\Config\ReinitableConfigInterface;
use Magento\Framework\App\Config\Storage\WriterInterface as ConfigWriter;
use Magento\Framework\App\State;
use Magento\Framework\ObjectManagerInterface;
use Ordo\Automation\Model\Push\PushSender;
use Ordo\Automation\Model\PushSubscription;
use Ordo\Automation\Model\Rcs\TwilioRcsSender;
use Ordo\Automation\Model\Sms\TwilioSmsSender;
use Ordo\Automation\Model\TestMode\SendTestMode;
use Ordo\Automation\Model\WhatsApp\WhatsAppSender;
use PHPUnit\Framework\TestCase;

/**
 * Send test mode, wired through real DI: the plugin really sits in front of every provider
 * sender (including the two Twilio senders, which only inherit it from their shared base class),
 * so in test mode nothing reaches Twilio, the WhatsApp API or a push service. This install has
 * no real provider credentials, so a send that did get through would fail rather than return a
 * stand-in id.
 */
class SendTestModeTest extends TestCase
{
    private const string CONFIG_PATH_ENABLED = 'ordo_channels/test_mode/enabled';

    private static ObjectManagerInterface $objectManager;

    public static function setUpBeforeClass(): void
    {
        require_once BP . '/app/bootstrap.php';
        $bootstrap = Bootstrap::create(BP, $_SERVER);
        self::$objectManager = $bootstrap->getObjectManager();
        self::$objectManager->get(State::class)->setAreaCode('crontab');

        self::$objectManager->get(ConfigWriter::class)->save(self::CONFIG_PATH_ENABLED, 1);
        self::$objectManager->get(ReinitableConfigInterface::class)->reinit();
    }

    public static function tearDownAfterClass(): void
    {
        self::$objectManager->get(ConfigWriter::class)->delete(self::CONFIG_PATH_ENABLED);
        self::$objectManager->get(ReinitableConfigInterface::class)->reinit();
    }

    public function testSmsAndRcsDoNotReachTwilio(): void
    {
        $smsId = self::$objectManager->create(TwilioSmsSender::class)->send('+15551234567', 'hello');
        $rcsId = self::$objectManager->create(TwilioRcsSender::class)->send('+15551234567', 'hello');

        self::assertStringStartsWith(SendTestMode::SUPPRESSED_PROVIDER_ID_PREFIX, $smsId);
        self::assertStringStartsWith(SendTestMode::SUPPRESSED_PROVIDER_ID_PREFIX, $rcsId);
    }

    public function testWhatsAppDoesNotReachTheProvider(): void
    {
        $sender = self::$objectManager->create(WhatsAppSender::class);

        self::assertStringStartsWith(
            SendTestMode::SUPPRESSED_PROVIDER_ID_PREFIX,
            $sender->send('+15551234567', 'order_update', 'en', [])
        );
        self::assertStringStartsWith(
            SendTestMode::SUPPRESSED_PROVIDER_ID_PREFIX,
            $sender->sendFreeform('+15551234567', 'hello')
        );
    }

    public function testPushDoesNotReachThePushService(): void
    {
        $subscription = self::$objectManager->create(PushSubscription::class);
        $subscription->setData('endpoint', 'https://push.invalid/ordo-test-mode');

        // A real attempt would fail: the endpoint can't resolve and no VAPID keys are set.
        self::$objectManager->create(PushSender::class)->send($subscription, '{"title":"hello"}');

        $this->addToAssertionCount(1);
    }
}
