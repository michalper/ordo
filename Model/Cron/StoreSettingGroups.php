<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Cron;

use Magento\Store\Model\StoreManagerInterface;

/**
 * A cron run has no store of its own, so a setting read without one is the default store view's.
 * This groups the store views that share the same settings: the cron runs its query once per group,
 * which is once in all when every store view has the same ones. See docs/adr/0152.
 */
class StoreSettingGroups
{
    public function __construct(
        private readonly StoreManagerInterface $storeManager
    ) {
    }

    /**
     * @template T of array<string, int|float|string>
     * @param callable(int): (T|null) $settings the settings of a store view, null when the feature is off there
     * @return list<array{storeIds: list<int>|null, settings: T}> storeIds is null when the group is every store view
     */
    public function group(callable $settings): array
    {
        $stores = $this->storeManager->getStores();
        $groups = [];
        foreach ($stores as $store) {
            $storeId = (int) $store->getId();
            $storeSettings = $settings($storeId);
            if ($storeSettings === null) {
                continue;
            }

            $key = implode('|', $storeSettings);
            $groups[$key]['settings'] = $storeSettings;
            $groups[$key]['storeIds'][] = $storeId;
        }

        return array_map(
            static fn (array $group): array => [
                'storeIds' => count($group['storeIds']) === count($stores) ? null : $group['storeIds'],
                'settings' => $group['settings'],
            ],
            array_values($groups)
        );
    }
}
