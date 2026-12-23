<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\ResourceModel\OrderApproval;

use Magento\Framework\Model\ResourceModel\Db\Collection\AbstractCollection;
use Ordo\Automation\Model\OrderApproval as OrderApprovalModel;
use Ordo\Automation\Model\ResourceModel\OrderApproval as OrderApprovalResource;
use Ordo\Automation\Setup\Patch\Data\AddPendingApprovalOrderStatus;

class Collection extends AbstractCollection
{
    protected function _construct(): void
    {
        $this->_init(OrderApprovalModel::class, OrderApprovalResource::class);
    }

    /**
     * Approvals still pending after the given cutoff timestamp — the escalation cron's input. Only
     * while the order itself still waits: canceling it or changing its status in the admin leaves the
     * approval row pending, but there is nothing left to approve.
     */
    public function addStalePendingFilter(string $cutoff): self
    {
        $this->addFieldToFilter('status', OrderApprovalModel::STATUS_PENDING);
        $this->addFieldToFilter('created_at', ['lteq' => $cutoff]);
        $waitingOrderIds = $this->getConnection()->select()
            ->from($this->getTable('sales_order'), ['entity_id'])
            ->where('status = ?', AddPendingApprovalOrderStatus::STATUS_PENDING_APPROVAL);
        $this->getSelect()->where('main_table.order_id IN (' . $waitingOrderIds->assemble() . ')');
        return $this;
    }

    /**
     * Only approvals whose held order belongs to the given store view - the escalation cron reads
     * its settings per store view. A subquery rather than a join, because sales_order has its own
     * status/created_at columns that would make addStalePendingFilter()'s unqualified ones
     * ambiguous.
     */
    public function addOrderStoreFilter(int $storeId): self
    {
        $orderIds = $this->getConnection()->select()
            ->from($this->getTable('sales_order'), ['entity_id'])
            ->where('store_id = ?', $storeId);
        $this->getSelect()->where('main_table.order_id IN (' . $orderIds->assemble() . ')');
        return $this;
    }
}
