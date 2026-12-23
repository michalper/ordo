<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\Recommendation;

use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ResourceModel\Product\Collection;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Ordo\Automation\Model\Recommendation\ProductPageResolver;
use PHPUnit\Framework\TestCase;

class ProductPageResolverTest extends TestCase
{
    public function testAVariantIsShownOnThePagesOfItsParents(): void
    {
        $collection = $this->createMock(Collection::class);
        $collection->expects(self::once())->method('addAttributeToFilter')
            ->with('sku', ['in' => ['Mug', 'SHIRT-red', 'shirt-blue', 'gone']]);
        $collection->expects(self::once())->method('addAttributeToSelect')->with('visibility');
        $collection->method('getIterator')->willReturn(new \ArrayIterator([
            $this->product('3', 'Mug', '4'),
            $this->product('7', 'Shirt-Red', '1'),
            $this->product('8', 'Shirt-Blue', '1'),
        ]));

        $select = $this->createMock(Select::class);
        $select->expects(self::once())->method('from')
            ->with(['r' => 'pre_catalog_product_relation'], ['child_id'])->willReturnSelf();
        $select->expects(self::once())->method('joinInner')
            ->with(['p' => 'pre_catalog_product_entity'], 'p.entity_id = r.parent_id', ['sku'])->willReturnSelf();
        $select->expects(self::once())->method('where')->with('r.child_id IN (?)', [7, 8])->willReturnSelf();
        $select->expects(self::once())->method('order')->with(['r.child_id', 'r.parent_id'])->willReturnSelf();
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->method('fetchAll')->willReturn([
            ['child_id' => '7', 'sku' => 'Shirt'],
            ['child_id' => '7', 'sku' => 'Outfit'],
            ['child_id' => '8', 'sku' => 'Shirt'],
        ]);

        self::assertSame(
            ['mug' => ['Mug'], 'shirt-red' => ['Shirt', 'Outfit'], 'shirt-blue' => ['Shirt']],
            $this->resolver($collection, $connection)->resolve(['Mug', 'SHIRT-red', 'shirt-blue', 'gone'])
        );
    }

    public function testParentsAreNotLookedUpWithoutVariants(): void
    {
        $collection = $this->createStub(Collection::class);
        $collection->method('getIterator')->willReturn(new \ArrayIterator([$this->product('3', 'Mug', '4')]));
        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects(self::never())->method('select');

        self::assertSame(['mug' => ['Mug']], $this->resolver($collection, $connection)->resolve(['Mug']));
    }

    public function testAnEmptyListNeedsNoQuery(): void
    {
        $factory = $this->createMock(CollectionFactory::class);
        $factory->expects(self::never())->method('create');

        self::assertSame(
            [],
            (new ProductPageResolver($factory, $this->createStub(ResourceConnection::class)))->resolve([])
        );
    }

    private function resolver(Collection $collection, AdapterInterface $connection): ProductPageResolver
    {
        $factory = $this->createStub(CollectionFactory::class);
        $factory->method('create')->willReturn($collection);
        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(static fn (string $table): string => 'pre_' . $table);

        return new ProductPageResolver($factory, $resourceConnection);
    }

    private function product(string $id, string $sku, string $visibility): Product
    {
        $product = $this->createStub(Product::class);
        $product->method('getId')->willReturn($id);
        $product->method('getSku')->willReturn($sku);
        $product->method('getVisibility')->willReturn($visibility);

        return $product;
    }
}
