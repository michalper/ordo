<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\Queue;

use Ordo\Automation\Model\BackgroundJob\BackgroundJobInterface;
use Ordo\Automation\Model\BackgroundJob\BackgroundJobState;
use Ordo\Automation\Model\Queue\BackgroundJobConsumer;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class BackgroundJobConsumerTest extends TestCase
{
    public function testClaimsRunsAndStoresTheResult(): void
    {
        $job = $this->createMock(BackgroundJobInterface::class);
        $job->expects(self::once())->method('run')->willReturn('Did 3 things.');

        $state = $this->createMock(BackgroundJobState::class);
        $state->expects(self::once())->method('claimQueued')->with('some_job')->willReturn(true);
        $state->expects(self::once())->method('finish')->with('some_job', 'Did 3 things.');

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('error');

        (new BackgroundJobConsumer($state, $logger, ['some_job' => $job]))->execute('some_job');
    }

    public function testDoesNotRunAJobItCouldNotClaim(): void
    {
        $job = $this->createMock(BackgroundJobInterface::class);
        $job->expects(self::never())->method('run');

        $state = $this->createMock(BackgroundJobState::class);
        $state->method('claimQueued')->willReturn(false);
        $state->expects(self::never())->method('finish');

        (new BackgroundJobConsumer($state, $this->createStub(LoggerInterface::class), ['some_job' => $job]))
            ->execute('some_job');
    }

    public function testDropsAndLogsAMessageForAnUnknownJob(): void
    {
        $state = $this->createMock(BackgroundJobState::class);
        $state->expects(self::never())->method('claimQueued');

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')
            ->with('Ordo_Automation: dropped a background job message for unknown job "nope"');

        (new BackgroundJobConsumer($state, $logger, ['some_job' => $this->createStub(BackgroundJobInterface::class)]))
            ->execute('nope');
    }

    public function testAFailedRunIsLoggedAndStoredAsTheResultSoTheLockIsReleased(): void
    {
        $job = $this->createStub(BackgroundJobInterface::class);
        $job->method('run')->willThrowException(new \RuntimeException('db gone'));

        $state = $this->createMock(BackgroundJobState::class);
        $state->method('claimQueued')->willReturn(true);
        $state->expects(self::once())->method('finish')->with('some_job', 'Failed: db gone');

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')
            ->with('Ordo_Automation: background job "some_job" failed: db gone');

        (new BackgroundJobConsumer($state, $logger, ['some_job' => $job]))->execute('some_job');
    }
}
