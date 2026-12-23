<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\ProductFeed;

use Magento\Catalog\Helper\Data as CatalogHelper;
use Magento\Catalog\Model\Product;
use Magento\Store\Model\Store;
use Magento\Tax\Model\Config as TaxConfig;
use Ordo\Automation\Model\ProductFeed\StorefrontTax;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class StorefrontTaxTest extends TestCase
{
    /** @var list<array{float, bool, bool}> price, with tax, rounded */
    private array $asked = [];

    #[DataProvider('displaySettings')]
    public function testAsksForThePriceTheStoreShows(int $displayType, bool $withTax, float $expected): void
    {
        $tax = $this->tax($displayType);

        self::assertSame($expected, $tax->apply($this->product('2'), 9.99, $this->store(1)));
        self::assertSame([[1000000.0, $withTax, false]], $this->asked);
    }

    /**
     * @return array<string, array{int, bool, float}>
     */
    public static function displaySettings(): array
    {
        return [
            'without tax' => [TaxConfig::DISPLAY_TYPE_EXCLUDING_TAX, false, 9.99],
            'with tax' => [TaxConfig::DISPLAY_TYPE_INCLUDING_TAX, true, 12.29],
            'both' => [TaxConfig::DISPLAY_TYPE_BOTH, true, 12.29],
        ];
    }

    public function testMagentoCalculatesOncePerTaxClassAndStore(): void
    {
        $tax = $this->tax(TaxConfig::DISPLAY_TYPE_INCLUDING_TAX);

        $tax->apply($this->product('2'), 10.0, $this->store(1));
        self::assertSame(24.6, $tax->apply($this->product('2'), 20.0, $this->store(1)));
        self::assertCount(1, $this->asked);

        $tax->apply($this->product('3'), 10.0, $this->store(1));
        $tax->apply($this->product('2'), 10.0, $this->store(2));
        $tax->apply($this->product(null), 10.0, $this->store(1));
        self::assertCount(4, $this->asked);
    }

    private function tax(int $displayType): StorefrontTax
    {
        $helper = $this->createStub(CatalogHelper::class);
        $helper->method('getTaxPrice')->willReturnCallback(function (
            Product $product,
            float $price,
            bool $withTax,
            null $shippingAddress,
            null $billingAddress,
            null $customerTaxClass,
            Store $store,
            null $priceIncludesTax,
            bool $round
        ): float {
            $this->asked[] = [$price, $withTax, $round];

            return $withTax ? $price * 1.23 : $price;
        });
        $config = $this->createStub(TaxConfig::class);
        $config->method('getPriceDisplayType')->willReturn($displayType);

        return new StorefrontTax($helper, $config);
    }

    private function product(?string $taxClassId): Product
    {
        $product = $this->createStub(Product::class);
        $product->method('getData')->willReturnMap([['tax_class_id', null, $taxClassId]]);

        return $product;
    }

    private function store(int $id): Store
    {
        $store = $this->createStub(Store::class);
        $store->method('getId')->willReturn($id);

        return $store;
    }
}
