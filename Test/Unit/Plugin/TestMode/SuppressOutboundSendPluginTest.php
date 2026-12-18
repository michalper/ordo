<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Plugin\TestMode;

use Ordo\Automation\Model\Push\PushSender;
use Ordo\Automation\Model\PushSubscription;
use Ordo\Automation\Model\Sms\TwilioSmsSender;
use Ordo\Automation\Model\TestMode\SendTestMode;
use Ordo\Automation\Model\WhatsApp\WhatsAppSender;
use Ordo\Automation\Plugin\TestMode\SuppressOutboundSendPlugin;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class SuppressOutboundSendPluginTest extends TestCase
{
    #[AllowMockObjectsWithoutExpectations]
    public function testSendsNormallyWhenTestModeIsOff(): void
    {
        $plugin = new SuppressOutboundSendPlugin($this->testMode(enabled: false));

        $result = $plugin->aroundSend(
            $this->createStub(TwilioSmsSender::class),
            fn (string $to, string $message) => 'SM-' . $to . '-' . $message,
            '+48600000000',
            'hello'
        );

        self::assertSame('SM-+48600000000-hello', $result);
        self::assertSame(
            'WA-real',
            $plugin->aroundSendFreeform($this->createStub(WhatsAppSender::class), fn () => 'WA-real', '+48600000000', 'hi')
        );
    }

    public function testStopsSmsAndReturnsTheStandInIdInTestMode(): void
    {
        $testMode = $this->testMode(enabled: true);
        $testMode->expects(self::once())->method('suppress')->with('SMS/RCS', '+48600000000')->willReturn('test-mode-1');
        $plugin = new SuppressOutboundSendPlugin($testMode);

        $result = $plugin->aroundSend(
            $this->createStub(TwilioSmsSender::class),
            fn () => self::fail('A test-mode SMS must never reach Twilio.'),
            '+48600000000',
            'hello'
        );

        self::assertSame('test-mode-1', $result);
    }

    public function testStopsWhatsAppTemplateAndFreeformMessagesInTestMode(): void
    {
        $testMode = $this->testMode(enabled: true);
        $testMode->expects(self::exactly(2))->method('suppress')->with('WhatsApp', '+48600000000')->willReturn('test-mode-2');
        $plugin = new SuppressOutboundSendPlugin($testMode);
        $whatsApp = $this->createStub(WhatsAppSender::class);
        $neverSend = fn () => self::fail('A test-mode WhatsApp message must never reach the provider.');

        self::assertSame('test-mode-2', $plugin->aroundSend($whatsApp, $neverSend, '+48600000000', 'order_update', 'en', []));
        self::assertSame('test-mode-2', $plugin->aroundSendFreeform($whatsApp, $neverSend, '+48600000000', 'hi'));
    }

    public function testStopsPushInTestMode(): void
    {
        $subscription = $this->createStub(PushSubscription::class);
        $subscription->method('getEndpoint')->willReturn('https://push.example.test/abc');
        $testMode = $this->testMode(enabled: true);
        $testMode->expects(self::once())->method('suppress')->with('push', 'https://push.example.test/abc');
        $plugin = new SuppressOutboundSendPlugin($testMode);

        $result = $plugin->aroundSend(
            $this->createStub(PushSender::class),
            fn () => self::fail('A test-mode push must never reach the push service.'),
            $subscription,
            '{}'
        );

        self::assertNull($result);
    }

    private function testMode(bool $enabled): SendTestMode&MockObject
    {
        $testMode = $this->createMock(SendTestMode::class);
        $testMode->method('isEnabled')->willReturn($enabled);

        return $testMode;
    }
}
