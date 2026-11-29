<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\Campaign;

use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\Campaign\UnconfiguredChannelActionsChecker;
use PHPUnit\Framework\TestCase;

class UnconfiguredChannelActionsCheckerTest extends TestCase
{
    private Config $config;
    private UnconfiguredChannelActionsChecker $checker;

    protected function setUp(): void
    {
        $this->config = $this->createStub(Config::class);
        $this->checker = new UnconfiguredChannelActionsChecker($this->config);
    }

    public function testReturnsEmptyWhenNoActionRowsAtAll(): void
    {
        self::assertSame([], $this->checker->findUnconfiguredChannelLabels([]));
    }

    public function testReturnsEmptyWhenNoChannelActionIsUsedEvenIfUnconfigured(): void
    {
        $this->config->method('isSmsFullyConfigured')->willReturn(false);

        $rows = [['type' => 'tag_customer', 'params' => []]];

        self::assertSame([], $this->checker->findUnconfiguredChannelLabels($rows));
    }

    public function testReturnsEmptyWhenEveryUsedChannelIsFullyConfigured(): void
    {
        $this->config->method('isSmsFullyConfigured')->willReturn(true);
        $this->config->method('isWhatsAppFullyConfigured')->willReturn(true);

        $rows = [
            ['type' => 'send_sms', 'params' => []],
            ['type' => 'send_whatsapp', 'params' => []],
        ];

        self::assertSame([], $this->checker->findUnconfiguredChannelLabels($rows));
    }

    public function testFlagsSmsWhenUsedAndNotConfigured(): void
    {
        $this->config->method('isSmsFullyConfigured')->willReturn(false);

        $rows = [['type' => 'send_sms', 'params' => []]];

        self::assertSame(['SMS'], $this->checker->findUnconfiguredChannelLabels($rows));
    }

    public function testFlagsWhatsAppWhenUsedAndNotConfigured(): void
    {
        $this->config->method('isWhatsAppFullyConfigured')->willReturn(false);

        $rows = [['type' => 'send_whatsapp', 'params' => []]];

        self::assertSame(['WhatsApp'], $this->checker->findUnconfiguredChannelLabels($rows));
    }

    public function testFlagsPushWhenUsedAndNotConfigured(): void
    {
        $this->config->method('isPushFullyConfigured')->willReturn(false);

        $rows = [['type' => 'send_push', 'params' => []]];

        self::assertSame(['push notifications'], $this->checker->findUnconfiguredChannelLabels($rows));
    }

    public function testFlagsEveryUnconfiguredChannelUsedInOneCampaignInAStableOrder(): void
    {
        $this->config->method('isSmsFullyConfigured')->willReturn(false);
        $this->config->method('isWhatsAppFullyConfigured')->willReturn(false);
        $this->config->method('isPushFullyConfigured')->willReturn(false);

        // Posted in an arbitrary (reverse) order - the result should still always list SMS,
        // WhatsApp, push in that fixed order, not whatever order the rows happened to post in.
        $rows = [
            ['type' => 'send_push', 'params' => []],
            ['type' => 'send_whatsapp', 'params' => []],
            ['type' => 'send_sms', 'params' => []],
        ];

        self::assertSame(['SMS', 'WhatsApp', 'push notifications'], $this->checker->findUnconfiguredChannelLabels($rows));
    }

    public function testEachChannelIsOnlyCheckedOnceEvenWithMultipleRowsOfTheSameType(): void
    {
        // A local mock (not $this->config, a plain stub elsewhere in this file) specifically
        // because this is the one assertion here that needs call-count expectations rather than
        // just a canned return value.
        $config = $this->createMock(Config::class);
        $config->expects(self::once())->method('isSmsFullyConfigured')->willReturn(false);
        $checker = new UnconfiguredChannelActionsChecker($config);

        $rows = [
            ['type' => 'send_sms', 'params' => []],
            ['type' => 'send_sms', 'params' => []],
        ];

        self::assertSame(['SMS'], $checker->findUnconfiguredChannelLabels($rows));
    }

    public function testIgnoresRowsWithAMissingOrNonStringType(): void
    {
        $this->config->method('isSmsFullyConfigured')->willReturn(false);

        $rows = [
            ['params' => []],
            ['type' => '', 'params' => []],
            ['type' => 42, 'params' => []],
            'not even an array',
        ];

        self::assertSame([], $this->checker->findUnconfiguredChannelLabels($rows));
    }
}
