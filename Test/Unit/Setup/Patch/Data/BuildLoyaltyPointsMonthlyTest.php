<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Setup\Patch\Data;

use Ordo\Automation\Model\Loyalty\LoyaltyMonthlyTotals;
use Ordo\Automation\Setup\Patch\Data\BuildLoyaltyPointsMonthly;
use PHPUnit\Framework\TestCase;

class BuildLoyaltyPointsMonthlyTest extends TestCase
{
    public function testFillsTheMonthlyTotalsOnUpgrade(): void
    {
        $totals = $this->createMock(LoyaltyMonthlyTotals::class);
        $totals->expects(self::once())->method('recount')->willReturn(12);
        $patch = new BuildLoyaltyPointsMonthly($totals);

        self::assertSame($patch, $patch->apply());
        self::assertSame([], BuildLoyaltyPointsMonthly::getDependencies());
        self::assertSame([], $patch->getAliases());
    }
}
