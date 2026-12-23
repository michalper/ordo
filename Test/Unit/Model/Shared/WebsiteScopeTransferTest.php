<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\Shared;

use Magento\Store\Api\Data\WebsiteInterface;
use Magento\Store\Model\StoreManagerInterface;
use Ordo\Automation\Model\Shared\WebsiteScopeTransfer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class WebsiteScopeTransferTest extends TestCase
{
    public function testWritesCodesAndSkipsAWebsiteThatIsGone(): void
    {
        $rows = array_map(function (mixed $id): \Magento\Framework\Model\AbstractModel {
            $row = $this->createStub(\Magento\Framework\Model\AbstractModel::class);
            $row->method('getData')->willReturnMap([['website_id', null, $id]]);

            return $row;
        }, ['2', '99', null, '1']);

        self::assertSame(['shop_b', 'base'], $this->transfer()->toCodes($rows));
    }

    #[DataProvider('fileValues')]
    public function testReadsIdsOfThisShop(mixed $codes, ?array $expected): void
    {
        self::assertSame($expected, $this->transfer()->toIds($codes));
    }

    /**
     * @return array<string, array{mixed, list<int>|null}>
     */
    public static function fileValues(): array
    {
        return [
            'file from before this version' => [null, null],
            'every website' => [[], null],
            'not a list' => ['base', null],
            'one known' => [['shop_b'], [2]],
            'known and unknown' => [['nowhere', 'base'], [1]],
            'none known' => [['nowhere'], []],
            'broken values' => [[['base'], 7], []],
        ];
    }

    private function transfer(): WebsiteScopeTransfer
    {
        $websites = [];
        foreach ([1 => 'base', 2 => 'shop_b'] as $id => $code) {
            $website = $this->createStub(WebsiteInterface::class);
            $website->method('getId')->willReturn((string) $id);
            $website->method('getCode')->willReturn($code);
            $websites[$id] = $website;
        }
        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getWebsites')->willReturn($websites);

        return new WebsiteScopeTransfer($storeManager);
    }
}
