<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Campaign;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Ordo\Automation\Model\CountsCreditedOrdersTrait;

/**
 * Recounts one campaign's row of ordo_campaign_stats, the totals the campaign comparison report
 * shows (docs/adr/0130):
 *  - sent: ordo_campaign_outcome_log rows of the campaign, all variants, plus the sends pruned into
 *    ordo_campaign_outcome_rollup (docs/adr/0137); without the holdout group, which got no message
 *    (docs/adr/0057);
 *  - converted: the distinct, not canceled orders those sends are credited with, the same as
 *    CampaignOutcomeLogger::getStats();
 *  - revenue: ordo_campaign_attribution.attributed_revenue (deduplicated per order and campaign,
 *    unlike outcome_log.order_id);
 *  - avg_converted_clv: average CLV score of the distinct customers the campaign converted.
 * Every query is bound to one campaign_id, the leading column of an index on each log.
 */
class CampaignStatsCounter
{
    use CountsCreditedOrdersTrait;

    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly DateTime $dateTime
    ) {
    }

    /**
     * Campaign ids, the ones recounted longest ago (or never) first.
     *
     * @return int[]
     */
    public function campaignIdsByOldestRefresh(): array
    {
        $connection = $this->resourceConnection->getConnection();
        $select = $connection->select()
            ->from(['c' => $this->resourceConnection->getTableName('ordo_campaign')], ['entity_id'])
            ->joinLeft(
                ['s' => $this->resourceConnection->getTableName('ordo_campaign_stats')],
                's.campaign_id = c.entity_id',
                []
            )
            ->order(['s.refreshed_at ASC', 'c.entity_id ASC']);

        $ids = [];
        foreach ($connection->fetchCol($select) as $id) {
            if (is_numeric($id)) {
                $ids[] = (int) $id;
            }
        }

        return $ids;
    }

    public function recount(int $campaignId): void
    {
        $connection = $this->resourceConnection->getConnection();
        $outcomeTable = $this->resourceConnection->getTableName('ordo_campaign_outcome_log');

        $sent = (int) $connection->fetchOne(
            $connection->select()
                ->from($outcomeTable, [new \Zend_Db_Expr('COUNT(*)')])
                ->where('campaign_id = ?', $campaignId)
                ->where('is_holdout = ?', 0)
        );
        $credited = $this->creditedOrders(
            'ordo_campaign_outcome_log',
            [],
            ['campaign_id = ?' => $campaignId, 'is_holdout = ?' => 0]
        );
        // Sends pruned from the log (docs/adr/0137) still count; none of them converted.
        $prunedSent = (int) $connection->fetchOne(
            $connection->select()
                ->from(
                    $this->resourceConnection->getTableName('ordo_campaign_outcome_rollup'),
                    [new \Zend_Db_Expr('COALESCE(SUM(sent), 0)')]
                )
                ->where('campaign_id = ?', $campaignId)
                ->where('is_holdout = ?', 0)
        );
        $revenue = $connection->fetchOne(
            $connection->select()
                ->from(
                    $this->resourceConnection->getTableName('ordo_campaign_attribution'),
                    [new \Zend_Db_Expr('COALESCE(SUM(attributed_revenue), 0)')]
                )
                ->where('campaign_id = ?', $campaignId)
        );
        // Distinct customers first, so one converted more than once counts once.
        $convertedCustomers = $connection->select()
            ->distinct(true)
            ->from(['o' => $outcomeTable], ['customer_id'])
            ->joinInner(
                ['so' => $this->resourceConnection->getTableName('sales_order')],
                'so.entity_id = o.order_id',
                []
            )
            ->where('o.campaign_id = ?', $campaignId)
            ->where('o.is_holdout = ?', 0)
            ->where('so.state IS NULL OR so.state != ?', 'canceled');
        $avgClv = $connection->fetchOne(
            $connection->select()
                ->from(['cc' => $convertedCustomers], [])
                ->joinInner(
                    ['clv' => $this->resourceConnection->getTableName('ordo_customer_clv_score')],
                    'clv.customer_id = cc.customer_id',
                    [new \Zend_Db_Expr('AVG(clv.clv_score)')]
                )
        );

        $connection->insertOnDuplicate(
            $this->resourceConnection->getTableName('ordo_campaign_stats'),
            [
                'campaign_id' => $campaignId,
                'sent' => $prunedSent + $sent,
                'converted' => $credited['']['orders'] ?? 0,
                'revenue' => is_numeric($revenue) ? (float) $revenue : 0.0,
                'avg_converted_clv' => is_numeric($avgClv) ? (float) $avgClv : null,
                'refreshed_at' => $this->dateTime->gmtDate(),
            ],
            ['sent', 'converted', 'revenue', 'avg_converted_clv', 'refreshed_at']
        );
    }
}
