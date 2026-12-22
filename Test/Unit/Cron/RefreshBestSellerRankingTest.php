<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Cron;

use Ordo\Automation\Cron\RefreshBestSellerRanking;
use Ordo\Automation\Model\Cron\CronRunLogger;
use Ordo\Automation\Model\ProductPerformance\PurchaseCountUpdater;
use Ordo\Automation\Model\Recommendation\BestSellerRanking;
use PHPUnit\Framework\TestCase;

class RefreshBestSellerRankingTest extends TestCase
{
    public function testCountsNewOrdersThenRefreshesTheRankingAndLogsHowManySkusItHolds(): void
    {
        $calls = [];
        $purchaseCountUpdater = $this->createMock(PurchaseCountUpdater::class);
        $purchaseCountUpdater->expects(self::once())->method('update')->willReturnCallback(
            static function () use (&$calls): array {
                $calls[] = 'update';

                return ['orders' => 1, 'recounted_skus' => 0];
            }
        );
        $bestSellerRanking = $this->createMock(BestSellerRanking::class);
        $bestSellerRanking->expects(self::once())->method('refresh')->willReturnCallback(
            static function () use (&$calls): int {
                $calls[] = 'refresh';

                return 17;
            }
        );

        $cronRunLogger = $this->createMock(CronRunLogger::class);
        $cronRunLogger->expects(self::once())->method('logSummary')
            ->with('ranked 17 best-selling product(s)');

        (new RefreshBestSellerRanking($purchaseCountUpdater, $bestSellerRanking, $cronRunLogger))->execute();

        self::assertSame(['update', 'refresh'], $calls);
    }
}
