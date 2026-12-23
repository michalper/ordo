<?php
declare(strict_types=1);

namespace Ordo\Automation\Setup\Patch\Data;

use Magento\Framework\Setup\ModuleDataSetupInterface;
use Magento\Framework\Setup\Patch\DataPatchInterface;

/**
 * Offer expiry reminders are now sent once per expiry date, stored in the reminder log. Reminders
 * sent before that have no date: they get the offer's current one, so that no customer receives a
 * second reminder about the same date after the upgrade.
 */
class FillOfferReminderExpiryDates implements DataPatchInterface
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

        $offers = $connection->select()
            ->join(
                ['o' => $this->moduleDataSetup->getTable('ordo_offer')],
                'o.entity_id = l.offer_id',
                ['expires_at' => 'o.expires_at']
            )
            ->where('l.expires_at IS NULL');
        $connection->query($connection->updateFromSelect(
            $offers,
            ['l' => $this->moduleDataSetup->getTable('ordo_offer_reminder_log')]
        ));

        return $this;
    }
}
