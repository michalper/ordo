<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\ResourceModel\Rfm\Grid;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Data\Collection\Db\FetchStrategyInterface;
use Magento\Framework\Data\Collection\EntityFactoryInterface;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\View\Element\UiComponent\DataProvider\SearchResult;
use Psr\Log\LoggerInterface;

/**
 * Backing collection for the standalone RFM report grid (ordo_rfm_listing). Unlike the module's
 * other Grid\Collections this one has no entity table of its own - it lists customer_entity
 * joined to the scores Cron\RecomputeRfmScores stores nightly in ordo_customer_rfm_score
 * (order count, spend, last order date and the 1-5 quintiles). Nothing is aggregated over the
 * order history inside the admin request: on a store with 500k orders the old live GROUP BY plus
 * three window functions over every customer took 9-10 s per grid load (and the COUNT query
 * repeated it). The trade-off is freshness - the grid shows the scores as of the last nightly run
 * (the page header says when), the same scores segment conditions and Customer 360 already use.
 * A customer registered since that run shows empty score columns until the next one.
 *
 * SearchResult supports a null resourceModel (getResource() then falls back to
 * ResourceConnection), which is what this uses — there is no Ordo resource model for
 * customer_entity and inventing one just to satisfy the constructor would be worse. mainTable
 * and identifierName come from etc/di.xml; ResourceConnection is injected explicitly so table
 * names still get the installation's table prefix.
 */
class Collection extends SearchResult
{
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
        private readonly ResourceConnection $rfmResourceConnection,
        $mainTable = 'customer_entity',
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

    /**
     * customer_entity LEFT JOINed to its stored score row by primary key, so every customer appears
     * exactly once. The derived columns are plain joined columns now, but ordo_rfm_listing.xml
     * still offers filters only on the customer_entity columns, as before.
     */
    protected function _initSelect(): void
    {
        parent::_initSelect();

        $this->getSelect()->joinLeft(
            ['rfm_score' => $this->rfmResourceConnection->getTableName('ordo_customer_rfm_score')],
            'rfm_score.customer_id = main_table.entity_id',
            [
                'frequency' => 'rfm_score.frequency',
                'monetary' => 'rfm_score.monetary',
                'last_order_at' => 'rfm_score.last_order_at',
                // Days since the stored last order, counted from now. DATEDIFF is calendar-day
                // arithmetic in the database's timezone, so at a day boundary it can differ by
                // one from RfmCalculator's PHP floor((now - last_order) / 86400) - this is a
                // report view, segment membership is always decided by RfmCalculator.
                'recency_days' => new \Zend_Db_Expr('DATEDIFF(NOW(), rfm_score.last_order_at)'),
                'recency_quintile' => 'rfm_score.recency_quintile',
                'frequency_quintile' => 'rfm_score.frequency_quintile',
                'monetary_quintile' => 'rfm_score.monetary_quintile',
                // The standard "555" RFM notation (best on all three) down to "111".
                'rfm_score' => new \Zend_Db_Expr(
                    'CONCAT(rfm_score.recency_quintile, rfm_score.frequency_quintile, rfm_score.monetary_quintile)'
                ),
            ]
        );
    }
}
