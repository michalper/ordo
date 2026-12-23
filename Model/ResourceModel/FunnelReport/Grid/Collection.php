<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\ResourceModel\FunnelReport\Grid;

use Magento\Framework\View\Element\UiComponent\DataProvider\SearchResult;
use Ordo\Automation\Model\ResourceModel\FiltersByColumnExpressionTrait;

/**
 * Backing collection for the standalone purchase funnel report grid (ordo_funnelreport_listing) -
 * one row per calendar day, extending the real ordo_funnel_daily_stats table with computed columns, same
 * "extend the real select, don't replace it" shape Model\ResourceModel\ProductPerformance\Grid\
 * Collection already uses (unlike Model\ResourceModel\CohortRetention\Grid\Collection, which has
 * no backing table of its own and is the one deliberate exception to this).
 *
 * product_view_visitors/cart_add_visitors/checkout_start_visitors come straight from
 * ordo_funnel_daily_stats (Cron\CalculateFunnelMetrics keeps it current - see that class's own
 * docblock for why it can't be computed live, same reasoning ordo_product_performance already
 * established), and so does completed_order_visitors, recounted from sales_order by the same
 * cron (Model\Funnel\CompletedOrderCounter) - joining sales_order here grouped the whole order
 * history on every grid load, 0.5-1.3 s per query on 500k orders (docs/adr/0129).
 *
 * Every stage here is scoped to customer_id IS NOT NULL - see
 * docs/adr/0031 for why that scope has to be uniform across every stage, not just the last one,
 * or the drop-off percentages between stages would be structurally meaningless.
 */
class Collection extends SearchResult
{
    use FiltersByColumnExpressionTrait;

    /** Column => [visitors of that stage, visitors of the stage before]. */
    private const array DROP_OFF_STAGES = [
        'cart_add_drop_off_rate' => ['cart_add_visitors', 'product_view_visitors'],
        'checkout_start_drop_off_rate' => ['checkout_start_visitors', 'cart_add_visitors'],
        'completed_order_drop_off_rate' => ['completed_order_visitors', 'checkout_start_visitors'],
    ];

    protected function _initSelect(): void
    {
        parent::_initSelect();

        $this->getSelect()->columns(array_map(
            static fn (string $expression): \Zend_Db_Expr => new \Zend_Db_Expr($expression),
            $this->computedColumnExpressions()
        ));
    }

    private function dropOffRate(string $stage, string $previousStage): string
    {
        // ROUND((1 - next_stage / NULLIF(this_stage, 0)) * 100, 1) - percentage points,
        // same convention CohortRetention\Grid\Collection's own retention_rate column
        // already uses (store the already-multiplied value, label the column "(%)"), not
        // a raw 0..1 fraction. NULLIF guards the zero-visitor case (no rate to show, not
        // a 100% drop-off - nobody reached this stage at all that day), same guard
        // ProductPerformance\Grid\Collection's own abandon_rate uses.
        return sprintf('ROUND((1 - (main_table.%s / NULLIF(main_table.%s, 0))) * 100, 1)', $stage, $previousStage);
    }

    /**
     * @return array<string, string>
     */
    private function computedColumnExpressions(): array
    {
        $expressions = [];
        foreach (self::DROP_OFF_STAGES as $column => [$stage, $previousStage]) {
            $expressions[$column] = $this->dropOffRate($stage, $previousStage);
        }

        return $expressions;
    }
}
