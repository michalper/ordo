<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Cron;

use Magento\Framework\DB\Select;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use Ordo\Automation\Model\Cron\CustomerStoreFilter;
use Ordo\Automation\Model\Cron\StoreSettingGroups;

trait MakesStoreSettingGroupsTrait
{
    private function makeStoreSettingGroups(int ...$storeIds): StoreSettingGroups
    {
        $stores = [];
        foreach ($storeIds === [] ? [1] : $storeIds as $storeId) {
            $store = $this->createStub(StoreInterface::class);
            $store->method('getId')->willReturn($storeId);
            $stores[$storeId] = $store;
        }
        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getStores')->willReturn($stores);

        return new StoreSettingGroups($storeManager);
    }

    /**
     * Knows no customers: every list stays as it is, a query gets a condition a test can look for.
     */
    private function makeCustomerStoreFilter(): CustomerStoreFilter
    {
        $filter = $this->createStub(CustomerStoreFilter::class);
        $filter->method('keep')->willReturnArgument(0);
        $filter->method('apply')->willReturnCallback(
            static function (Select $select, string $column, ?array $storeIds): void {
                if ($storeIds !== null) {
                    $select->where($column . ' of a customer of store', $storeIds);
                }
            }
        );

        return $filter;
    }
}
