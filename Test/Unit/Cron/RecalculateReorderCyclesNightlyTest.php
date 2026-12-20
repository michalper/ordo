<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Cron;

use Ordo\Automation\Cron\CalculateReorderCycle;
use Ordo\Automation\Cron\RecalculateReorderCyclesNightly;
use Ordo\Automation\Model\BackgroundJob\BackgroundJobState;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class RecalculateReorderCyclesNightlyTest extends TestCase
{
    use MakesCronRunLoggerTrait;

    public function testRecalculatesUnderTheRecalculateNowLockAndReleasesIt(): void
    {
        $calls = [];
        $calculator = $this->createMock(CalculateReorderCycle::class);
        $calculator->expects(self::once())->method('execute')->willReturnCallback(function () use (&$calls): int {
            $calls[] = 'recalculate';
            return 3;
        });
        $jobState = $this->createMock(BackgroundJobState::class);
        $jobState->expects(self::once())->method('claimForScheduledRun')->with('reorder_cycle_recalculation')
            ->willReturnCallback(function () use (&$calls): bool {
                $calls[] = 'claim';
                return true;
            });
        $jobState->expects(self::once())->method('release')->with('reorder_cycle_recalculation')
            ->willReturnCallback(function () use (&$calls): void {
                $calls[] = 'release';
            });

        $this->makeCron($calculator, $jobState, $this->createStub(LoggerInterface::class))->execute();

        self::assertSame(['claim', 'recalculate', 'release'], $calls);
    }

    public function testSkipsWhileARecalculationFromTheAdminIsQueuedOrRunning(): void
    {
        $calculator = $this->createMock(CalculateReorderCycle::class);
        $calculator->expects(self::never())->method('execute');
        $jobState = $this->createMock(BackgroundJobState::class);
        $jobState->method('claimForScheduledRun')->willReturn(false);
        $jobState->expects(self::never())->method('release');

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')->with(
            'Ordo_Automation: skipped the reorder cycle recalculation: one started from the admin is queued or running.'
        );

        $this->makeCron($calculator, $jobState, $logger)->execute();
    }

    public function testReleasesTheLockWhenTheRecalculationFails(): void
    {
        $calculator = $this->createStub(CalculateReorderCycle::class);
        $calculator->method('execute')->willThrowException(new \RuntimeException('boom'));
        $jobState = $this->createMock(BackgroundJobState::class);
        $jobState->method('claimForScheduledRun')->willReturn(true);
        $jobState->expects(self::once())->method('release')->with('reorder_cycle_recalculation');

        $this->expectExceptionMessage('boom');
        $this->makeCron($calculator, $jobState, $this->createStub(LoggerInterface::class))->execute();
    }

    private function makeCron(
        CalculateReorderCycle $calculator,
        BackgroundJobState $jobState,
        LoggerInterface $logger
    ): RecalculateReorderCyclesNightly {
        return new RecalculateReorderCyclesNightly($calculator, $jobState, $this->makeCronRunLogger($logger));
    }
}
