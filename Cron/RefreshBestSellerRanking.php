<?php
declare(strict_types=1);

namespace Ordo\Automation\Cron;

use Ordo\Automation\Model\Cron\CronRunLogger;
use Ordo\Automation\Model\Recommendation\BestSellerRanking;

/**
 * Recomputes the store-wide best-seller ranking product recommendations fall back on (see
 * Model\Recommendation\BestSellerRanking) - once here instead of inside every storefront request
 * that needs it.
 */
class RefreshBestSellerRanking
{
    public function __construct(
        private readonly BestSellerRanking $bestSellerRanking,
        private readonly CronRunLogger $cronRunLogger
    ) {
    }

    public function execute(): void
    {
        $count = $this->bestSellerRanking->refresh();
        $this->cronRunLogger->logSummary(sprintf('ranked %d best-selling product(s)', $count));
    }
}
