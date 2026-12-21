<?php
declare(strict_types=1);

namespace Ordo\Automation\Setup\Patch\Data;

use Magento\Framework\Setup\Patch\DataPatchInterface;
use Ordo\Automation\Model\Loyalty\LoyaltyMonthlyTotals;

/**
 * ordo_loyalty_points_monthly is new (docs/adr/0131): fill it on upgrade so the loyalty points
 * report isn't empty until the first hourly cron run.
 */
class BuildLoyaltyPointsMonthly implements DataPatchInterface
{
    public function __construct(
        private readonly LoyaltyMonthlyTotals $loyaltyMonthlyTotals
    ) {
    }

    public static function getDependencies(): array
    {
        return [];
    }

    public function getAliases(): array
    {
        return [];
    }

    public function apply(): self
    {
        $this->loyaltyMonthlyTotals->recount();

        return $this;
    }
}
