<?php
declare(strict_types=1);

namespace Ordo\Automation\Setup\Patch\Data;

use Magento\Framework\Setup\ModuleDataSetupInterface;
use Magento\Framework\Setup\Patch\DataPatchInterface;

/**
 * The customer_inactive, customer_anniversary and segment_blast trigger claim tables now have an
 * ON DELETE CASCADE foreign key to ordo_campaign, so a deleted campaign takes its claims with it.
 * Before that, those rows stayed behind forever. setup:upgrade adds the foreign keys with foreign
 * key checks off, so claims of campaigns deleted earlier stay unless they are deleted here once.
 */
class DeleteOrphanedTriggerClaims implements DataPatchInterface
{
    public const array CLAIM_TABLES = [
        'ordo_customer_inactive_trigger_claim',
        'ordo_customer_anniversary_trigger_claim',
        'ordo_segment_blast_trigger_claim',
    ];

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
        $campaignTable = $this->moduleDataSetup->getTable('ordo_campaign');

        foreach (self::CLAIM_TABLES as $table) {
            $orphans = $connection->select()
                ->from(['claim' => $this->moduleDataSetup->getTable($table)], [])
                ->joinLeft(['c' => $campaignTable], 'c.entity_id = claim.campaign_id', [])
                ->where('c.entity_id IS NULL');
            $connection->query($connection->deleteFromSelect($orphans, 'claim'));
        }

        return $this;
    }
}
