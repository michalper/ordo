<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model;

use Magento\Store\Api\Data\GroupInterface;
use Magento\Store\Api\Data\WebsiteInterface;
use Magento\Store\Model\StoreManagerInterface;
use Ordo\Automation\Model\WebsiteDefaultStores;
use PHPUnit\Framework\TestCase;

class WebsiteDefaultStoresTest extends TestCase
{
    public function testAWebsiteWithoutStoreViewsIsLeftOut(): void
    {
        $websites = [];
        foreach (['1' => '10', '7' => '70', '8' => '80'] as $websiteId => $groupId) {
            $website = $this->createStub(WebsiteInterface::class);
            $website->method('getId')->willReturn((string) $websiteId);
            $website->method('getDefaultGroupId')->willReturn($groupId);
            $websites[] = $website;
        }
        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getWebsites')->willReturn($websites);
        $storeManager->method('getGroup')->willReturnCallback(function (string $groupId): GroupInterface {
            $group = $this->createStub(GroupInterface::class);
            $group->method('getDefaultStoreId')->willReturn([10 => '1', 70 => '4', 80 => '0'][$groupId]);

            return $group;
        });

        self::assertSame([1 => 1, 7 => 4], (new WebsiteDefaultStores($storeManager))->getStoreIds());
    }
}
