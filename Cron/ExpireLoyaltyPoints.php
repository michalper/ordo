<?php
declare(strict_types=1);

namespace Ordo\Automation\Cron;

use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\Cron\StoreSettingGroups;
use Ordo\Automation\Model\LoyaltyPointsManager;

/**
 * Daily - a no-op when Helper\Config::getLoyaltyPointsExpiryDays() is 0 (never expire, the
 * default). See LoyaltyPointsManager::expireOldEarnedPoints() for the actual expiry logic.
 */
class ExpireLoyaltyPoints
{
    public function __construct(
        private readonly LoyaltyPointsManager $loyaltyPointsManager,
        private readonly Config $config,
        private readonly StoreSettingGroups $storeSettingGroups
    ) {
    }

    public function execute(): void
    {
        $groups = $this->storeSettingGroups->group(function (int $storeId): ?array {
            $expiryDays = $this->config->getLoyaltyPointsExpiryDays($storeId);

            return $expiryDays > 0 ? ['expiryDays' => $expiryDays] : null;
        });
        foreach ($groups as $group) {
            $this->loyaltyPointsManager->expireOldEarnedPoints($group['settings']['expiryDays'], $group['storeIds']);
        }
    }
}
