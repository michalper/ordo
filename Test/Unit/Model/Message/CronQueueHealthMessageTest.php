<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\Message;

use Magento\Framework\Notification\MessageInterface;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\Health\CronQueueHealth;
use Ordo\Automation\Model\Message\CronQueueHealthMessage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CronQueueHealthMessageTest extends TestCase
{
    private const string CRON_PART = 'none of its scheduled jobs has run in the last 30 minutes.'
        . ' Check that the Magento cron job is running.';
    private const string QUEUE_PART = 'queued campaign tasks have waited more than 15 minutes.'
        . ' Check that the queue consumers are running.';

    /**
     * @return array<string, array{bool, int, bool, list<string>}>
     */
    public static function stateProvider(): array
    {
        return [
            'all running' => [false, 0, false, []],
            'cron stopped' => [true, 0, true, [self::CRON_PART]],
            'queue stuck' => [false, 4, true, [self::QUEUE_PART]],
            'both' => [true, 4, true, [self::CRON_PART, self::QUEUE_PART]],
        ];
    }

    /**
     * @param list<string> $expectedParts
     */
    #[DataProvider('stateProvider')]
    public function testShowsWhichPartStopped(bool $cronStalled, int $stuck, bool $displayed, array $expectedParts): void
    {
        $health = $this->createMock(CronQueueHealth::class);
        // Both checks run once per page however often the admin asks for the message.
        $health->expects(self::once())->method('isCronStalled')->willReturn($cronStalled);
        $health->expects(self::atMost(1))->method('countStuckQueueMessages')->willReturn($stuck);

        $message = new CronQueueHealthMessage($this->config(enabled: true), $health);

        self::assertSame($displayed, $message->isDisplayed());
        $text = $message->getText();
        // Only the part that actually stopped is named.
        foreach ([self::CRON_PART, self::QUEUE_PART] as $part) {
            in_array($part, $expectedParts, true)
                ? self::assertStringContainsString($part, $text)
                : self::assertStringNotContainsString($part, $text);
        }
        if (in_array(self::QUEUE_PART, $expectedParts, true)) {
            self::assertStringContainsString($stuck . ' ' . self::QUEUE_PART, $text);
        }
        if ($expectedParts !== []) {
            self::assertStringStartsWith('Ordo Automation is not sending reminders or campaigns: ', $text);
        }
        self::assertSame(MessageInterface::SEVERITY_MAJOR, $message->getSeverity());
        self::assertSame('ordo_automation_cron_queue_health', $message->getIdentity());
    }

    public function testHiddenAndNothingCheckedWhenTurnedOff(): void
    {
        $health = $this->createMock(CronQueueHealth::class);
        $health->expects(self::never())->method('isCronStalled');
        $health->expects(self::never())->method('countStuckQueueMessages');

        self::assertFalse((new CronQueueHealthMessage($this->config(enabled: false), $health))->isDisplayed());
    }

    private function config(bool $enabled): Config
    {
        $config = $this->createStub(Config::class);
        $config->method('isHealthAdminWarningEnabled')->willReturn($enabled);

        return $config;
    }
}
