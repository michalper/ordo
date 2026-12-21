<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Cron;

use Ordo\Automation\Cron\RefreshCampaignStats;
use Ordo\Automation\Model\Campaign\CampaignStatsCounter;
use Ordo\Automation\Model\Cron\CronRunLogger;
use Ordo\Automation\Model\Cron\RunTimeBudget;
use PHPUnit\Framework\TestCase;

class RefreshCampaignStatsTest extends TestCase
{
    public function testRecountsEveryCampaignOldestFirstWithinTheBudget(): void
    {
        $counter = $this->createMock(CampaignStatsCounter::class);
        $counter->method('campaignIdsByOldestRefresh')->willReturn([7, 3, 9]);
        $recounted = [];
        $counter->expects(self::exactly(3))->method('recount')->willReturnCallback(
            function (int $id) use (&$recounted): void {
                $recounted[] = $id;
            }
        );
        $budget = $this->createMock(RunTimeBudget::class);
        $budget->expects(self::once())->method('deadline')->with(240)->willReturn(1000);
        $budget->method('isPast')->with(1000)->willReturn(false);
        $logger = $this->createMock(CronRunLogger::class);
        $logger->expects(self::once())->method('logSummary')->with('recounted 3 of 3 campaign(s)');

        (new RefreshCampaignStats($counter, $budget, $logger))->execute();

        self::assertSame([7, 3, 9], $recounted);
    }

    public function testStopsWhenTheBudgetRunsOutAndLeavesTheRestForTheNextRun(): void
    {
        $counter = $this->createMock(CampaignStatsCounter::class);
        $counter->method('campaignIdsByOldestRefresh')->willReturn([7, 3, 9]);
        $counter->expects(self::once())->method('recount')->with(7);
        $budget = $this->createStub(RunTimeBudget::class);
        $budget->method('deadline')->willReturn(1000);
        $budget->method('isPast')->willReturnOnConsecutiveCalls(false, true);
        $logger = $this->createMock(CronRunLogger::class);
        $logger->expects(self::once())->method('logSummary')->with('recounted 1 of 3 campaign(s)');

        (new RefreshCampaignStats($counter, $budget, $logger))->execute();
    }
}
