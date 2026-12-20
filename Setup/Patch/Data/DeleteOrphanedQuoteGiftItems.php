<?php
declare(strict_types=1);

namespace Ordo\Automation\Setup\Patch\Data;

use Magento\Framework\Setup\ModuleDataSetupInterface;
use Magento\Framework\Setup\Patch\DataPatchInterface;

/**
 * ordo_quote_gift_item now has ON DELETE CASCADE foreign keys to quote and quote_item, so a gift
 * row goes away with its cart line (removed by the customer, or the whole cart deleted by
 * Magento's expired-quote cleanup). Before that, those rows stayed behind forever. setup:upgrade
 * adds the foreign keys with foreign key checks off, so the rows already orphaned stay unless
 * they are deleted here once. Deleting by missing quote_item covers missing quotes too: a quote's
 * items are deleted by Magento's own cascade from quote.
 */
class DeleteOrphanedQuoteGiftItems implements DataPatchInterface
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

        $orphans = $connection->select()
            ->from(['gi' => $this->moduleDataSetup->getTable('ordo_quote_gift_item')], [])
            ->joinLeft(['qi' => $this->moduleDataSetup->getTable('quote_item')], 'qi.item_id = gi.quote_item_id', [])
            ->where('qi.item_id IS NULL');
        $connection->query($connection->deleteFromSelect($orphans, 'gi'));

        return $this;
    }
}
