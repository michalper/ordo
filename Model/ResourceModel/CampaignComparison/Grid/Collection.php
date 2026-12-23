<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\ResourceModel\CampaignComparison\Grid;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Data\Collection\Db\FetchStrategyInterface;
use Magento\Framework\Data\Collection\EntityFactoryInterface;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\View\Element\UiComponent\DataProvider\SearchResult;
use Ordo\Automation\Model\ResourceModel\FiltersByColumnExpressionTrait;
use Psr\Log\LoggerInterface;

/**
 * Backing collection for the standalone cross-campaign comparison report grid
 * (ordo_campaigncomparison_listing) - same "no entity table of its own, everything in
 * _initSelect()" shape as Model\ResourceModel\RevenueAnalytics\Grid\Collection, but one row per
 * CAMPAIGN (ordo_campaign is the main table, so a campaign with zero sends still shows as an
 * honest 0/0/$0 row) rather than one row per order.
 *
 * Revenue comes from ordo_campaign_attribution (Model\Campaign\AttributionCalculator's
 * already-deduplicated equal-weight multi-touch split, unique on order_id+campaign_id), not
 * ordo_campaign_outcome_log.order_id - that column isn't unique (CampaignOutcomeLogger::markActed()
 * can credit more than one row to the same order, the same fan-out RevenueAnalytics\Grid\
 * Collection had to work around with a MIN(campaign_id) tie-break), and using it here would both
 * double-count revenue AND double-count sent/converted if two campaigns shared the same order.
 * sent/converted still come from ordo_campaign_outcome_log, grouped by campaign_id only (ignoring
 * variant - this report ranks CAMPAIGNS against each other, not split-test variants within one;
 * Model\CampaignFunnelStats already gives the per-variant breakdown for a single campaign).
 *
 * avg_converted_clv is the average ordo_customer_clv_score.clv_score (Model\Clv\ClvCalculator's
 * already-stored projection, not recomputed here) across the DISTINCT customers this campaign
 * converted - null, not 0, when a campaign has converted nobody yet, since 0 would misleadingly
 * read as "converts low-value customers" rather than "no data yet."
 *
 * All four are counted per campaign by Model\Campaign\CampaignStatsCounter and stored in
 * ordo_campaign_stats by an hourly cron (docs/adr/0130), so they can be up to about an hour old.
 */
class Collection extends SearchResult
{
    use FiltersByColumnExpressionTrait;

    private const string SENT_EXPR = 'COALESCE(stats.sent, 0)';

    private const string CONVERTED_EXPR = 'COALESCE(stats.converted, 0)';

    private const string REVENUE_EXPR = 'COALESCE(stats.revenue, 0)';

    private const string CONVERSION_RATE_EXPR = 'CASE WHEN COALESCE(stats.sent, 0) > 0'
        . ' THEN ROUND((stats.converted / stats.sent) * 100, 1) ELSE 0 END';

    /**
     * @param string $mainTable
     * @param string|null $resourceModel
     * @param string|null $identifierName
     * @param string|null $connectionName
     */
    public function __construct(
        EntityFactoryInterface $entityFactory,
        LoggerInterface $logger,
        FetchStrategyInterface $fetchStrategy,
        ManagerInterface $eventManager,
        private readonly ResourceConnection $campaignComparisonResourceConnection,
        $mainTable = 'ordo_campaign',
        $resourceModel = null,
        $identifierName = 'entity_id',
        $connectionName = null
    ) {
        parent::__construct(
            $entityFactory,
            $logger,
            $fetchStrategy,
            $eventManager,
            $mainTable,
            $resourceModel,
            $identifierName,
            $connectionName
        );
    }

    protected function _initSelect(): void
    {
        parent::_initSelect();

        // Stored per campaign by Cron\RefreshCampaignStats (docs/adr/0130); aggregating the
        // outcome and attribution logs here cost seconds per load once they held ~1M rows.
        $this->getSelect()
            ->joinLeft(
                ['stats' => $this->campaignComparisonResourceConnection->getTableName('ordo_campaign_stats')],
                'stats.campaign_id = main_table.entity_id',
                []
            )
            ->columns([
                'sent' => new \Zend_Db_Expr(self::SENT_EXPR),
                'converted' => new \Zend_Db_Expr(self::CONVERTED_EXPR),
                'conversion_rate' => new \Zend_Db_Expr(self::CONVERSION_RATE_EXPR),
                'revenue' => new \Zend_Db_Expr(self::REVENUE_EXPR),
                'avg_converted_clv' => 'stats.avg_converted_clv',
            ]);
    }

    /**
     * @return array<string, string>
     */
    private function computedColumnExpressions(): array
    {
        return [
            'sent' => self::SENT_EXPR,
            'converted' => self::CONVERTED_EXPR,
            'revenue' => self::REVENUE_EXPR,
            'conversion_rate' => self::CONVERSION_RATE_EXPR,
        ];
    }
}
