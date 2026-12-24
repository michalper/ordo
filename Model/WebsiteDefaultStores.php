<?php
declare(strict_types=1);

namespace Ordo\Automation\Model;

use Magento\Store\Model\StoreManagerInterface;

/**
 * Magento's customer import writes store 0 (the admin) when the file names no store view. Such a
 * customer belongs to the default store view of their website.
 */
class WebsiteDefaultStores
{
    public function __construct(
        private readonly StoreManagerInterface $storeManager
    ) {
    }

    /**
     * @return array<int, int> website id => id of its default store view
     */
    public function getStoreIds(): array
    {
        $storeIds = [];
        foreach ($this->storeManager->getWebsites() as $website) {
            $group = $this->storeManager->getGroup((string) $website->getDefaultGroupId());
            $storeIds[(int) $website->getId()] = (int) $group->getDefaultStoreId();
        }

        return array_filter($storeIds);
    }
}
