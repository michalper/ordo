<?php
declare(strict_types=1);

namespace Ordo\Automation\Setup\Patch\Data;

use Magento\Framework\FlagManager;
use Magento\Framework\Setup\ModuleDataSetupInterface;
use Magento\Framework\Setup\Patch\DataPatchInterface;
use Ordo\Automation\Model\ProductPerformance\PurchaseCountUpdater;

/**
 * Purchase counts used to include both order lines of a configurable product. This takes the extra
 * ones off once, for the orders counted so far, so the report and the best sellers stay complete
 * while it happens; PurchaseCountUpdater counts new orders right.
 */
class CorrectConfigurablePurchaseCounts implements DataPatchInterface
{
    public function __construct(
        private readonly ModuleDataSetupInterface $moduleDataSetup,
        private readonly FlagManager $flagManager
    ) {
    }

    public static function getDependencies(): array
    {
        return [];
    }

    public function getAliases(): array
    {
        return [];
    }

    public function apply(): self
    {
        $countedUpTo = $this->flagManager->getFlagData(PurchaseCountUpdater::ORDER_WATERMARK_FLAG);
        if (!is_numeric($countedUpTo)) {
            return $this;
        }

        $connection = $this->moduleDataSetup->getConnection();
        $extra = $connection->select()
            ->from(['oi' => $this->moduleDataSetup->getTable('sales_order_item')], [
                'sku' => 'oi.sku',
                'qty' => new \Zend_Db_Expr('SUM(oi.qty_ordered)'),
            ])
            ->joinInner(['o' => $this->moduleDataSetup->getTable('sales_order')], 'o.entity_id = oi.order_id', [])
            ->where('oi.product_type = ?', 'configurable')
            ->where('o.state != ?', 'canceled')
            ->where('o.entity_id <= ?', (int) $countedUpTo)
            ->group('oi.sku');
        $connection->query(sprintf(
            'UPDATE %s AS performance INNER JOIN (%s) AS extra ON extra.sku = performance.sku'
            . ' SET performance.purchase_count = GREATEST(performance.purchase_count - extra.qty, 0)',
            $connection->quoteIdentifier($this->moduleDataSetup->getTable('ordo_product_performance')),
            $extra->assemble()
        ));

        return $this;
    }
}
