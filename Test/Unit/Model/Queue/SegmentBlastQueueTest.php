<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\Queue;

use Magento\Framework\Lock\LockManagerInterface;
use Magento\Framework\MessageQueue\PublisherInterface;
use Magento\Framework\Serialize\Serializer\Json;
use Ordo\Automation\Cron\DispatchSegmentBlastCampaigns;
use Ordo\Automation\Model\Queue\SegmentBlastQueue;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SegmentBlastQueueTest extends TestCase
{
    private function queue(
        int $messages,
        LockManagerInterface $lockManager,
        DispatchSegmentBlastCampaigns $segmentBlast
    ): SegmentBlastQueue {
        $publisher = $this->createMock(PublisherInterface::class);
        $publisher->expects(self::exactly($messages))->method('publish')
            ->with('ordo.automation.campaign.dispatch_bulk', '{"trigger_event":"segment_blast"}');

        return new SegmentBlastQueue($publisher, new Json(), $lockManager, $segmentBlast);
    }

    #[DataProvider('scans')]
    public function testTheScanStartsARunOnlyWhenNeeded(bool $isRunning, bool $somebodyWaits, int $messages): void
    {
        $lockManager = $this->createMock(LockManagerInterface::class);
        $lockManager->expects(self::once())->method('isLocked')->with('ordo_segment_blast')->willReturn($isRunning);
        $segmentBlast = $this->createMock(DispatchSegmentBlastCampaigns::class);
        $segmentBlast->method('hasCustomersLeft')->willReturn($somebodyWaits);
        $segmentBlast->expects(self::never())->method('execute');

        $this->queue($messages, $lockManager, $segmentBlast)->requestRun();
    }

    /**
     * @return array<string, array{bool, bool, int}>
     */
    public static function scans(): array
    {
        return [
            'somebody waits' => [false, true, 1],
            'nobody waits' => [false, false, 0],
            'a run is on' => [true, true, 0],
        ];
    }

    #[DataProvider('runs')]
    public function testARunAsksForTheNextOneOnlyWhenCustomersAreLeft(bool $continue, int $messages): void
    {
        $calls = [];
        $lockManager = $this->createMock(LockManagerInterface::class);
        $lockManager->expects(self::once())->method('lock')->with('ordo_segment_blast', 0)
            ->willReturnCallback(static function () use (&$calls): bool {
                $calls[] = 'lock';

                return true;
            });
        $lockManager->expects(self::once())->method('unlock')->with('ordo_segment_blast')
            ->willReturnCallback(static function () use (&$calls): bool {
                $calls[] = 'unlock';

                return true;
            });
        $segmentBlast = $this->createMock(DispatchSegmentBlastCampaigns::class);
        $segmentBlast->expects(self::once())->method('execute')->willReturnCallback(
            static function () use (&$calls): void {
                $calls[] = 'send';
            }
        );
        $segmentBlast->method('shouldContinueNow')->willReturn($continue);

        $this->queue($messages, $lockManager, $segmentBlast)->run();

        self::assertSame(['lock', 'send', 'unlock'], $calls);
    }

    /**
     * @return array<string, array{bool, int}>
     */
    public static function runs(): array
    {
        return ['customers left' => [true, 1], 'all reached' => [false, 0]];
    }

    public function testASecondRunAtTheSameTimeDoesNothing(): void
    {
        $lockManager = $this->createMock(LockManagerInterface::class);
        $lockManager->expects(self::once())->method('lock')->willReturn(false);
        $lockManager->expects(self::never())->method('unlock');
        $segmentBlast = $this->createMock(DispatchSegmentBlastCampaigns::class);
        $segmentBlast->expects(self::never())->method('execute');

        $this->queue(0, $lockManager, $segmentBlast)->run();
    }

    public function testAFailedRunFreesTheLock(): void
    {
        $lockManager = $this->createMock(LockManagerInterface::class);
        $lockManager->method('lock')->willReturn(true);
        $lockManager->expects(self::once())->method('unlock');
        $segmentBlast = $this->createStub(DispatchSegmentBlastCampaigns::class);
        $segmentBlast->method('execute')->willThrowException(new \RuntimeException('no database'));

        $this->expectExceptionMessage('no database');
        $this->queue(0, $lockManager, $segmentBlast)->run();
    }
}
