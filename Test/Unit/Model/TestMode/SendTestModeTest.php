<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\TestMode;

use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\TestMode\SendTestMode;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class SendTestModeTest extends TestCase
{
    public function testEmailGoesToTheCustomerWhenTestModeIsOff(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isSendTestModeEnabled')->willReturn(false);
        $config->method('getSendTestModeEmailRecipient')->willReturn('qa@example.test');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('info');

        $testMode = new SendTestMode($config, $logger);

        self::assertFalse($testMode->isEnabled());
        self::assertSame('jan@example.com', $testMode->emailRecipient('jan@example.com'));
    }

    public function testEmailGoesToTheTestAddressInTestMode(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isSendTestModeEnabled')->willReturn(true);
        $config->method('getSendTestModeEmailRecipient')->willReturn('qa@example.test');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')
            ->with('Ordo_Automation: test mode - email for jan@example.com sent to the test address instead.');

        $testMode = new SendTestMode($config, $logger);

        self::assertTrue($testMode->isEnabled());
        self::assertSame('qa@example.test', $testMode->emailRecipient('jan@example.com'));
    }

    public function testEmailIsNotSentInTestModeWithoutATestAddress(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isSendTestModeEnabled')->willReturn(true);
        $config->method('getSendTestModeEmailRecipient')->willReturn('');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')
            ->with('Ordo_Automation: test mode - email for jan@example.com not sent (no test address set).');

        self::assertNull((new SendTestMode($config, $logger))->emailRecipient('jan@example.com'));
    }

    public function testSuppressLogsTheStoppedMessageAndReturnsAStandInProviderId(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')
            ->with('Ordo_Automation: test mode - SMS message to +48600000000 not sent.');

        $providerId = (new SendTestMode($this->createStub(Config::class), $logger))->suppress('SMS', '+48600000000');

        self::assertMatchesRegularExpression('/^test-mode-[0-9a-f]{16}$/', $providerId);
    }
}
