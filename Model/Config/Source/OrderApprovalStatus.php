<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Config\Source;

use Magento\Framework\Data\OptionSourceInterface;
use Ordo\Automation\Model\OrderApproval;
use Ordo\Automation\Model\ResourceModel\OrderApproval\Grid\Collection as OrderApprovalGrid;

/**
 * The Order Approvals grid's "Status" column filter: every OrderApproval::STATUS_*, plus the one
 * status only the grid knows.
 */
class OrderApprovalStatus implements OptionSourceInterface
{
    /**
     * @return array<int, array{value: string, label: \Magento\Framework\Phrase}>
     */
    public function toOptionArray(): array
    {
        return [
            ['value' => OrderApproval::STATUS_PENDING, 'label' => __('Pending')],
            ['value' => OrderApproval::STATUS_APPROVED, 'label' => __('Approved')],
            ['value' => OrderApproval::STATUS_REJECTED, 'label' => __('Rejected')],
            ['value' => OrderApprovalGrid::STATUS_NO_LONGER_WAITING, 'label' => __('No Longer Waiting')],
        ];
    }
}
