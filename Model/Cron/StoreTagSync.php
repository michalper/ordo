<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Cron;

use Ordo\Automation\Model\CustomerTagManager;

/**
 * Keeps a tag in line with who qualifies for it, for a feature that can be on or off and set up
 * differently per store view (see StoreSettingGroups). Customers of a store view where the feature
 * is off keep the tag they have, exactly as when it is off everywhere.
 */
class StoreTagSync
{
    public function __construct(
        private readonly CustomerTagManager $customerTagManager,
        private readonly CustomerStoreFilter $customerStoreFilter
    ) {
    }

    /**
     * @template T of array<string, int|float|string>
     * @param list<array{storeIds: list<int>|null, settings: T}> $groups
     * @param callable(T, list<int>|null): int[] $qualifying customers who qualify under a group's
     *   settings; they are limited to the group's store views here
     * @return array{tagged: int, untagged: int[]}
     */
    public function sync(array $groups, callable $qualifying, string $tag): array
    {
        $customerIds = [];
        $activeStoreIds = [];
        foreach ($groups as ['storeIds' => $storeIds, 'settings' => $settings]) {
            $customerIds[] = $this->customerStoreFilter->keep($qualifying($settings, $storeIds), $storeIds);
            $activeStoreIds[] = $storeIds;
        }

        // A group for every store view (null) is always the only one.
        if (!in_array(null, $activeStoreIds, true)) {
            $tagged = $this->customerTagManager->getCustomerIdsWithTag($tag);
            $active = $this->customerStoreFilter->keep($tagged, array_merge(...array_filter($activeStoreIds)));
            $customerIds[] = array_diff($tagged, $active);
        }

        return $this->customerTagManager->syncTagForSet(array_merge(...$customerIds), $tag);
    }
}
