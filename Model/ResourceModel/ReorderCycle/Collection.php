<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\ResourceModel\ReorderCycle;

use Magento\Framework\Model\ResourceModel\Db\Collection\AbstractCollection;
use Ordo\Automation\Model\ReorderCycle as ReorderCycleModel;
use Ordo\Automation\Model\ResourceModel\ReorderCycle as ReorderCycleResource;

class Collection extends AbstractCollection
{
    protected function _construct(): void
    {
        $this->_init(ReorderCycleModel::class, ReorderCycleResource::class);
    }

    private const string REMINDER_LOG_TABLE = 'ordo_reorder_reminder_log';

    /**
     * Restrict the collection to cycles whose next expected order date has arrived (or passed).
     */
    public function addDueTodayFilter(string $today): self
    {
        $this->addFieldToFilter('next_expected_date', ['lteq' => $today]);
        return $this;
    }

    /**
     * Drop cycles whose next order was expected before the given date.
     */
    public function addExpectedSinceFilter(string $oldest): self
    {
        $this->addFieldToFilter('next_expected_date', ['gteq' => $oldest]);
        return $this;
    }

    /**
     * Drop cycles already reminded since the customer's last order. next_expected_date only
     * moves when a new order comes in, so without this a customer who stopped buying would get
     * the same reminder every day. A reminder sent on the same day as the last order belongs to
     * the previous cycle, hence the comparison against the day after last_order_date.
     */
    public function addNotRemindedSinceLastOrderFilter(): self
    {
        $alreadyReminded = $this->getConnection()->select()
            ->from(['reminder_log' => $this->getTable(self::REMINDER_LOG_TABLE)], [new \Zend_Db_Expr('1')])
            ->where('reminder_log.reorder_cycle_id = main_table.entity_id')
            ->where('reminder_log.sent_at >= DATE_ADD(main_table.last_order_date, INTERVAL 1 DAY)');

        $this->getSelect()->where('NOT EXISTS (' . $alreadyReminded . ')');
        return $this;
    }
}
