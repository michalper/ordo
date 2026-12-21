<?php
declare(strict_types=1);

namespace Ordo\Automation\Setup\Patch\Data;

use Magento\Framework\Setup\Patch\DataPatchInterface;
use Ordo\Automation\Model\Funnel\CompletedOrderCounter;

/**
 * ordo_funnel_daily_stats.completed_order_visitors is new (docs/adr/0129): Cron\CalculateFunnelMetrics
 * only recounts the last CompletedOrderCounter::RECOUNT_DAYS days, so every older day already in
 * the table is counted once here. One GROUP BY over sales_order, run once on setup:upgrade.
 */
class BackfillFunnelCompletedOrders implements DataPatchInterface
{
    public function __construct(
        private readonly CompletedOrderCounter $completedOrderCounter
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
        $this->completedOrderCounter->recount(null);

        return $this;
    }
}
