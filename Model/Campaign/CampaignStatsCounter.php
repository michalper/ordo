<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Campaign;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Stdlib\DateTime\DateTime;

/**
 * Recounts one campaign's row of ordo_campaign_stats, the totals the campaign comparison report
 * shows (docs/adr/0130). Same definitions the report used to compute live:
 *  - sent / converted: ordo_campaign_outcome_log rows of the campaign, all variants and holdouts,
 *    plus the sends pruned into ordo_campaign_outcome_rollup (docs/adr/0137), and those with
 *    acted_at set;
 *  - revenue: ordo_campaign_attribution.attributed_revenue (deduplicated per order and campaign,
 *    unlike outcome_log.order_id);
 *  - avg_converted_clv: average CLV score of the distinct customers the campaign converted.
 * Every query is bound to one campaign_id, the leading column of an index on each log.
 */
class CampaignStatsCounter
{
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

        $outcome = $connection->fetchRow(
            $connection->select()
                ->from($outcomeTable, [
                    'sent' => new \Zend_Db_Expr('COUNT(*)'),
                    'converted' => new \Zend_Db_Expr('COALESCE(SUM(acted_at IS NOT NULL), 0)'),
                ])
                ->where('campaign_id = ?', $campaignId)
        );
        // Sends pruned from the log (docs/adr/0137) still count; none of them converted.
        $prunedSent = (int) $connection->fetchOne(
            $connection->select()
                ->from(
                    $this->resourceConnection->getTableName('ordo_campaign_outcome_rollup'),
                    [new \Zend_Db_Expr('COALESCE(SUM(sent), 0)')]
                )
                ->where('campaign_id = ?', $campaignId)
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
            ->from($outcomeTable, ['customer_id'])
            ->where('campaign_id = ?', $campaignId)
            ->where('acted_at IS NOT NULL');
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
                'sent' => $prunedSent
                    + (is_array($outcome) && is_numeric($outcome['sent'] ?? null) ? (int) $outcome['sent'] : 0),
                'converted' => is_array($outcome) && is_numeric($outcome['converted'] ?? null)
                    ? (int) $outcome['converted']
                    : 0,
                'revenue' => is_numeric($revenue) ? (float) $revenue : 0.0,
                'avg_converted_clv' => is_numeric($avgClv) ? (float) $avgClv : null,
                'refreshed_at' => $this->dateTime->gmtDate(),
            ],
            ['sent', 'converted', 'revenue', 'avg_converted_clv', 'refreshed_at']
        );
    }
}
