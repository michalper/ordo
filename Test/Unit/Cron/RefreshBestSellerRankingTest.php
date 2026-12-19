<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Cron;

use Ordo\Automation\Cron\RefreshBestSellerRanking;
use Ordo\Automation\Model\Cron\CronRunLogger;
use Ordo\Automation\Model\Recommendation\BestSellerRanking;
use PHPUnit\Framework\TestCase;

class RefreshBestSellerRankingTest extends TestCase
{
    public function testRefreshesTheRankingAndLogsHowManySkusItHolds(): void
    {
        $bestSellerRanking = $this->createMock(BestSellerRanking::class);
        $bestSellerRanking->expects(self::once())->method('refresh')->willReturn(17);

        $cronRunLogger = $this->createMock(CronRunLogger::class);
        $cronRunLogger->expects(self::once())->method('logSummary')
            ->with('ranked 17 best-selling product(s)');

        (new RefreshBestSellerRanking($bestSellerRanking, $cronRunLogger))->execute();
    }
}
