<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Cron;

use Ordo\Automation\Cron\RefreshProductFeed;
use Ordo\Automation\Model\BackgroundJob\BackgroundJobState;
use Ordo\Automation\Model\ProductFeed\ProductFeedRefresher;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Ordo\Automation\Test\Unit\Cron\MakesCronRunLoggerTrait;

class RefreshProductFeedTest extends TestCase
{
    use MakesCronRunLoggerTrait;

    public function testExecuteDelegatesToRefresherAndLogsItsSummary(): void
    {
        $refresher = $this->createMock(ProductFeedRefresher::class);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')->with(
            self::stringContains('refreshed 2 product feed(s), 1 skipped (disabled), 0 failed')
        );

        $calls = [];
        $refresher->expects(self::once())->method('refreshAll')->willReturnCallback(function () use (&$calls): array {
            $calls[] = 'refresh';
            return ['generated' => 2, 'skipped' => 1, 'failed' => 0, 'totalProducts' => 5, 'errors' => []];
        });
        $jobState = $this->createMock(BackgroundJobState::class);
        $jobState->expects(self::once())->method('claimForScheduledRun')->with('product_feed_refresh')
            ->willReturnCallback(function () use (&$calls): bool {
                $calls[] = 'claim';
                return true;
            });
        $jobState->expects(self::once())->method('release')->with('product_feed_refresh')
            ->willReturnCallback(function () use (&$calls): void {
                $calls[] = 'release';
            });

        $cron = new RefreshProductFeed($refresher, $this->makeCronRunLogger($logger), $jobState);
        $cron->execute();

        self::assertSame(['claim', 'refresh', 'release'], $calls);
    }

    public function testSkipsWhileARefreshFromTheAdminIsQueuedOrRunning(): void
    {
        $refresher = $this->createMock(ProductFeedRefresher::class);
        $refresher->expects(self::never())->method('refreshAll');
        $jobState = $this->createMock(BackgroundJobState::class);
        $jobState->method('claimForScheduledRun')->willReturn(false);
        $jobState->expects(self::never())->method('release');

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')->with(
            'Ordo_Automation: skipped the product feed refresh: a refresh started from the admin is queued or running.'
        );

        (new RefreshProductFeed($refresher, $this->makeCronRunLogger($logger), $jobState))->execute();
    }

    public function testReleasesTheLockWhenTheRefreshFails(): void
    {
        $refresher = $this->createStub(ProductFeedRefresher::class);
        $refresher->method('refreshAll')->willThrowException(new \RuntimeException('boom'));
        $jobState = $this->createMock(BackgroundJobState::class);
        $jobState->method('claimForScheduledRun')->willReturn(true);
        $jobState->expects(self::once())->method('release')->with('product_feed_refresh');

        $this->expectExceptionMessage('boom');
        (new RefreshProductFeed($refresher, $this->makeCronRunLogger($this->createStub(LoggerInterface::class)), $jobState))->execute();
    }
}
