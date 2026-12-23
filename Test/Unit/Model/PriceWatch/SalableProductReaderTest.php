<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\PriceWatch;

use Magento\Catalog\Model\ResourceModel\Product\Collection;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\CatalogInventory\Model\ResourceModel\Stock\Status;
use Ordo\Automation\Model\PriceWatch\SalableProductReader;
use PHPUnit\Framework\TestCase;

class SalableProductReaderTest extends TestCase
{
    public function testReadsEveryProductOnceAndKeepsOnlyThoseInStock(): void
    {
        $collection = $this->createMock(Collection::class);
        $collection->expects(self::once())->method('addIdFilter')->with([10, 11, 12])->willReturnSelf();
        $collection->method('getAllIds')->willReturn(['11', '12']);
        $factory = $this->createStub(CollectionFactory::class);
        $factory->method('create')->willReturn($collection);
        $status = $this->createMock(Status::class);
        $status->expects(self::once())->method('addStockDataToCollection')->with($collection, true);

        self::assertSame([11 => true, 12 => true], (new SalableProductReader($factory, $status))->read([10, 10, 11, 12]));
    }

    public function testNoProductsNeedNoQuery(): void
    {
        $factory = $this->createMock(CollectionFactory::class);
        $factory->expects(self::never())->method('create');

        self::assertSame([], (new SalableProductReader($factory, $this->createStub(Status::class)))->read([]));
    }
}
