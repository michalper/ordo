<?php
declare(strict_types=1);

namespace Ordo\Automation\Cron;

use Ordo\Automation\Model\Cron\CronRunLogger;
use Ordo\Automation\Model\Loyalty\LoyaltyMonthlyTotals;

/**
 * Hourly rebuild of the loyalty points report's monthly totals (docs/adr/0131).
 */
class RefreshLoyaltyPointsMonthly
{
    public function __construct(
        private readonly LoyaltyMonthlyTotals $loyaltyMonthlyTotals,
        private readonly CronRunLogger $cronRunLogger
    ) {
    }

    public function execute(): void
    {
        $this->cronRunLogger->logSummary(sprintf(
            'loyalty points totals rebuilt for %d month(s)',
            $this->loyaltyMonthlyTotals->recount()
        ));
    }
}
