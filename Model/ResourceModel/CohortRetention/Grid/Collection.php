<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\ResourceModel\CohortRetention\Grid;

use Magento\Framework\View\Element\UiComponent\DataProvider\SearchResult;

/**
 * Backing collection for the standalone cohort retention report grid (ordo_cohortretention_listing):
 * reads ordo_cohort_retention (main table set in etc/di.xml), which Cron\RecomputeCohortRetention rebuilds every night
 * (Model\CohortRetention\CohortRetentionTableBuilder has the cohort rules). The grid used to
 * compute the whole cohort table from sales_order on every load (6 s page + 6 s count on 500k
 * orders); the trade-off is that it is as fresh as the last nightly run.
 *
 * A row is a (cohort_month, months_since_first_purchase) pair. Cohort = the calendar month of a
 * registered customer's first non-canceled order; months_since_first_purchase 0 is always 100% by
 * definition.
 *
 * Acquisition-campaign narrowing (docs/adr/0029): the table holds the cohort rows once for every
 * customer (acquisition_campaign_id 0) and once per campaign for only the customers whose first
 * order that campaign is credited with, so cohort_size/retention_rate are computed against the
 * narrowed customer set, not just filtered after the fact. addFieldToFilter('acquisition_campaign_id')
 * picks which set the grid shows; without it the grid shows every customer.
 */
class Collection extends SearchResult
{
    private int $acquisitionCampaignId = 0;

    /**
     * @param string|array<int|string, mixed> $field
     * @param string|array<string, mixed>|null $condition
     * @return $this
     */
    public function addFieldToFilter($field, $condition = null)
    {
        if ($field === 'acquisition_campaign_id' && $condition !== null) {
            $campaignId = (int) (is_array($condition) ? ($condition['eq'] ?? reset($condition)) : $condition);
            $this->acquisitionCampaignId = max(0, $campaignId);

            return $this;
        }

        return parent::addFieldToFilter($field, $condition);
    }

    /**
     * Applied while filters render (for both the page and the COUNT query), so the campaign
     * filter replaces the default "every customer" set instead of adding a second condition.
     */
    protected function _renderFiltersBefore()
    {
        $this->getSelect()->where('main_table.acquisition_campaign_id = ?', $this->acquisitionCampaignId);

        parent::_renderFiltersBefore();
    }

    /**
     * Within whatever the grid sorts by, rows read in month order (one cohort's curve top to
     * bottom) rather than in the arbitrary order equal sort values come back in.
     */
    protected function _renderOrders()
    {
        if (!$this->_isOrdersRendered) {
            parent::_renderOrders();
            $this->getSelect()->order('main_table.months_since_first_purchase ASC');
        }

        return $this;
    }
}
