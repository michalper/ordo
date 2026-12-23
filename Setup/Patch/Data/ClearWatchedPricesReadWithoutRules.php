<?php
declare(strict_types=1);

namespace Ordo\Automation\Setup\Patch\Data;

use Magento\Framework\Setup\ModuleDataSetupInterface;
use Magento\Framework\Setup\Patch\DataPatchInterface;

/**
 * Waiting price drop watches hold a price read without catalog price rules and customer groups.
 * Compared with the price the watcher really pays, a rule that has been running for months would
 * look like a new price drop for everyone. An empty known price makes the next scan record the
 * price and send nothing.
 */
class ClearWatchedPricesReadWithoutRules implements DataPatchInterface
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
        $this->moduleDataSetup->getConnection()->update(
            $this->moduleDataSetup->getTable('ordo_price_watch_subscription'),
            ['last_known_price' => null],
            ['watch_type = ?' => 'price_drop', 'notified_at IS NULL']
        );

        return $this;
    }
}
