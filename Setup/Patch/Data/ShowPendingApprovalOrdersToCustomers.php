<?php
declare(strict_types=1);

namespace Ordo\Automation\Setup\Patch\Data;

use Magento\Framework\Setup\ModuleDataSetupInterface;
use Magento\Framework\Setup\Patch\DataPatchInterface;

/**
 * Magento shows customers only the orders whose status is marked as visible on the storefront.
 * AddPendingApprovalOrderStatus never marked its status, so an order waiting for approval was
 * missing from "My Orders" and its page could not be opened.
 */
class ShowPendingApprovalOrdersToCustomers implements DataPatchInterface
{
    public function __construct(
        private readonly ModuleDataSetupInterface $moduleDataSetup
    ) {
    }

    /**
     * @return string[]
     */
    public static function getDependencies(): array
    {
        return [AddPendingApprovalOrderStatus::class];
    }

    public function getAliases(): array
    {
        return [];
    }

    public function apply(): self
    {
        $this->moduleDataSetup->getConnection()->update(
            $this->moduleDataSetup->getTable('sales_order_status_state'),
            ['visible_on_front' => 1],
            ['status = ?' => AddPendingApprovalOrderStatus::STATUS_PENDING_APPROVAL]
        );

        return $this;
    }
}
