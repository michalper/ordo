<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\BackgroundJob;

use Ordo\Automation\Cron\CalculateReorderCycle;
use Ordo\Automation\Model\BackgroundJob\ReorderCycleRecalculationJob;
use PHPUnit\Framework\TestCase;

class ReorderCycleRecalculationJobTest extends TestCase
{
    public function testRunsTheFullRecalculationAndReportsHowManyCyclesItWrote(): void
    {
        $calculate = $this->createMock(CalculateReorderCycle::class);
        $calculate->expects(self::once())->method('execute')->willReturn(42);

        self::assertSame('reorder_cycle_recalculation', ReorderCycleRecalculationJob::CODE);
        self::assertSame('Recalculated 42 reorder cycle(s).', (new ReorderCycleRecalculationJob($calculate))->run());
    }
}
