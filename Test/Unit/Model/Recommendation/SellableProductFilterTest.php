<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\Recommendation;

use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Attribute\Source\Status as ProductStatus;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Catalog\Model\ResourceModel\Product\Collection;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\CatalogInventory\Model\ResourceModel\Stock\Status as StockStatus;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Ordo\Automation\Model\Recommendation\ProductPageResolver;
use Ordo\Automation\Model\Recommendation\SellableProductFilter;
use PHPUnit\Framework\TestCase;

class SellableProductFilterTest extends TestCase
{
    public function testKeepsTheGivenOrderAndDropsWhatTheCollectionDoesNotReturn(): void
    {
        $store = $this->createStub(Store::class);
        $store->method('getId')->willReturn('2');
        $filters = [];
        $collection = $this->createMock(Collection::class);
        $collection->expects(self::once())->method('addStoreFilter')->with(2)->willReturnSelf();
        $collection->method('addAttributeToFilter')->willReturnCallback(
            function (string $attribute, mixed $condition) use (&$filters, $collection): Collection {
                $filters[$attribute] = $condition;

                return $collection;
            }
        );
        $collection->method('getIterator')->willReturn(
            new \ArrayIterator([$this->product('100'), $this->product('Shirt'), $this->product('Outfit')])
        );
        $collection->expects(self::once())->method('setFlag')->with('has_stock_status_filter', true);
        $stockStatus = $this->createMock(StockStatus::class);
        $stockStatus->expects(self::once())->method('addStockDataToCollection')->with($collection, true);

        $filter = $this->filter($collection, $store, $stockStatus, [
            'off' => ['off'],
            'shirt-red' => ['sold-out', 'SHIRT', 'Outfit'],
            '100' => ['100'],
            'shirt-blue' => ['SHIRT'],
        ]);

        self::assertSame(
            ['SHIRT', '100'],
            $filter->filter(['off', 'gone', 'Shirt-Red', '100', 'shirt-blue'])
        );
        self::assertSame(
            [
                'sku' => ['in' => ['off', 'sold-out', 'SHIRT', 'Outfit', '100', 'SHIRT']],
                'status' => ['eq' => ProductStatus::STATUS_ENABLED],
                'visibility' => ['neq' => Visibility::VISIBILITY_NOT_VISIBLE],
            ],
            $filters
        );
    }

    public function testAnEmptyListNeedsNoQuery(): void
    {
        $factory = $this->createMock(CollectionFactory::class);
        $factory->expects(self::never())->method('create');

        $filter = new SellableProductFilter(
            $factory,
            $this->createStub(StockStatus::class),
            $this->createStub(StoreManagerInterface::class),
            $this->createStub(ProductPageResolver::class)
        );
        self::assertSame([], $filter->filter([]));
    }

    /**
     * @param array<string, list<string>> $pages
     */
    private function filter(
        Collection $collection,
        Store $store,
        StockStatus $stockStatus,
        array $pages
    ): SellableProductFilter {
        $resolver = $this->createStub(ProductPageResolver::class);
        $resolver->method('resolve')->willReturn($pages);
        $factory = $this->createStub(CollectionFactory::class);
        $factory->method('create')->willReturn($collection);
        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);

        return new SellableProductFilter($factory, $stockStatus, $storeManager, $resolver);
    }

    private function product(string $sku): Product
    {
        $product = $this->createStub(Product::class);
        $product->method('getSku')->willReturn($sku);

        return $product;
    }
}
