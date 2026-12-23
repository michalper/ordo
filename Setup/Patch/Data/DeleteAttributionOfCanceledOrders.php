<?php
declare(strict_types=1);

namespace Ordo\Automation\Setup\Patch\Data;

use Magento\Framework\Setup\ModuleDataSetupInterface;
use Magento\Framework\Setup\Patch\DataPatchInterface;

/**
 * Campaign revenue used to include orders that were canceled. Model\Campaign\AttributionCalculator
 * now removes them as they are canceled; the ones canceled before that are removed here once.
 */
class DeleteAttributionOfCanceledOrders implements DataPatchInterface
{
    public function __construct(
        private readonly ModuleDataSetupInterface $moduleDataSetup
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
        $connection = $this->moduleDataSetup->getConnection();
        $canceled = $connection->select()
            ->from(['ca' => $this->moduleDataSetup->getTable('ordo_campaign_attribution')], [])
            ->joinInner(
                ['so' => $this->moduleDataSetup->getTable('sales_order')],
                'so.entity_id = ca.order_id',
                []
            )
            ->where('so.state = ?', 'canceled');
        $connection->query($connection->deleteFromSelect($canceled, 'ca'));

        return $this;
    }
}
