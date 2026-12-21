<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Cron;

use Ordo\Automation\Cron\RefreshLoyaltyPointsMonthly;
use Ordo\Automation\Model\Cron\CronRunLogger;
use Ordo\Automation\Model\Loyalty\LoyaltyMonthlyTotals;
use PHPUnit\Framework\TestCase;

class RefreshLoyaltyPointsMonthlyTest extends TestCase
{
    public function testRebuildsTheTotalsAndLogsTheMonthCount(): void
    {
        $totals = $this->createMock(LoyaltyMonthlyTotals::class);
        $totals->expects(self::once())->method('recount')->willReturn(37);
        $logger = $this->createMock(CronRunLogger::class);
        $logger->expects(self::once())->method('logSummary')->with('loyalty points totals rebuilt for 37 month(s)');

        (new RefreshLoyaltyPointsMonthly($totals, $logger))->execute();
    }
}
