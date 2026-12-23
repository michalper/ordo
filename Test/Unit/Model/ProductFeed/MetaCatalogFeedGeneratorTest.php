<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\ProductFeed;

use Magento\Catalog\Helper\Image as CatalogImageHelper;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory as ProductCollectionFactory;
use Magento\Directory\Model\Currency;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\ProductFeed\CatalogFeedProductFetcher;
use Ordo\Automation\Model\ProductFeed\MetaCatalogFeedGenerator;
use Ordo\Automation\Model\ProductFeed\StorefrontTax;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

class MetaCatalogFeedGeneratorTest extends TestCase
{
    private ProductCollectionFactory&\PHPUnit\Framework\MockObject\MockObject $productCollectionFactory;
    private CatalogImageHelper&\PHPUnit\Framework\MockObject\MockObject $catalogImageHelper;
    private StoreManagerInterface $storeManager;
    private Currency&\PHPUnit\Framework\MockObject\MockObject $baseCurrency;
    private Config $config;
    private MetaCatalogFeedGenerator $generator;

    protected function setUp(): void
    {
        $this->productCollectionFactory = $this->createMock(ProductCollectionFactory::class);
        $this->catalogImageHelper = $this->createMock(CatalogImageHelper::class);
        $this->catalogImageHelper->method('init')->willReturnSelf();
        $this->catalogImageHelper->method('getUrl')->willReturn('https://example.test/media/catalog/product/1.jpg');

        $this->baseCurrency = $this->createMock(Currency::class);
        $this->baseCurrency->method('convert')->willReturnCallback(static fn (float $price): float => $price);

        $store = $this->createStub(Store::class);
        $store->method('getCurrentCurrencyCode')->willReturn('USD');
        $store->method('getBaseCurrency')->willReturn($this->baseCurrency);
        $this->storeManager = $this->createStub(StoreManagerInterface::class);
        $this->storeManager->method('getStore')->willReturn($store);

        $this->config = $this->createStub(Config::class);
        $this->config->method('getMetaCatalogFeedDefaultBrand')->willReturn('Acme');

        $this->generator = new MetaCatalogFeedGenerator(
            new CatalogFeedProductFetcher($this->productCollectionFactory, $this->catalogImageHelper),
            $this->storeManager,
            $this->storefrontTax(),
            $this->config
        );
    }

    private function makeProduct(
        string $sku,
        string $name,
        string $url,
        float $price,
        bool $inStock,
        string $description = 'A great product'
    ): Product {
        $product = $this->createStub(Product::class);
        $product->method('getSku')->willReturn($sku);
        $product->method('getName')->willReturn($name);
        $product->method('getProductUrl')->willReturn($url);
        $product->method('getFinalPrice')->willReturn($price);
        $product->method('getData')->willReturnMap([
            ['description', $description],
            ['is_in_stock', $inStock],
            ['image', '/o/n/one.jpg'],
        ]);

        return $product;
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetFeedCodeAndContentType(): void
    {
        self::assertSame('meta_catalog', $this->generator->getFeedCode());
        self::assertSame('text/csv; charset=UTF-8', $this->generator->getContentType());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testIsEnabledDelegatesToConfig(): void
    {
        $config = $this->createMock(Config::class);
        $config->expects(self::once())->method('isMetaCatalogFeedEnabled')->with(1)->willReturn(true);

        $generator = new MetaCatalogFeedGenerator(
            new CatalogFeedProductFetcher($this->productCollectionFactory, $this->catalogImageHelper),
            $this->storeManager,
            $this->storefrontTax(),
            $config
        );

        self::assertTrue($generator->isEnabled(1));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGenerateRendersACsvRowForEachInStockAndOutOfStockProduct(): void
    {
        $inStockProduct = $this->makeProduct('SKU1', 'Product One', 'https://example.test/product-one.html', 19.99, true);
        $outOfStockProduct = $this->makeProduct('SKU2', 'Product Two', 'https://example.test/product-two.html', 29.5, false);

        $this->generator->startFeed(1);
        $this->generator->addProduct($inStockProduct);
        $this->generator->addProduct($outOfStockProduct);
        $result = $this->generator->finishFeed();

        self::assertSame(2, $result['productCount']);
        self::assertStringStartsWith('id,title,description,availability,condition,price,link,image_link,brand', $result['content']);
        self::assertStringContainsString('SKU1,Product One,A great product,in stock,new,19.99 USD,https://example.test/product-one.html,https://example.test/media/catalog/product/1.jpg,Acme', $result['content']);
        self::assertStringContainsString('SKU2,Product Two,A great product,out of stock,new,29.50 USD', $result['content']);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGenerateConvertsBasePriceToDisplayCurrency(): void
    {
        $product = $this->makeProduct('SKU1', 'Product One', 'https://example.test/product-one.html', 10.0, true);

        $this->baseCurrency = $this->createMock(Currency::class);
        $this->baseCurrency->expects(self::once())->method('convert')->with(10.0, 'USD')->willReturn(23.5);
        $store = $this->createStub(Store::class);
        $store->method('getCurrentCurrencyCode')->willReturn('USD');
        $store->method('getBaseCurrency')->willReturn($this->baseCurrency);
        $this->storeManager = $this->createStub(StoreManagerInterface::class);
        $this->storeManager->method('getStore')->willReturn($store);

        $this->generator = new MetaCatalogFeedGenerator(
            new CatalogFeedProductFetcher($this->productCollectionFactory, $this->catalogImageHelper),
            $this->storeManager,
            $this->storefrontTax(),
            $this->config
        );

        $this->generator->startFeed(1);
        $this->generator->addProduct($product);
        $result = $this->generator->finishFeed();

        self::assertStringContainsString('23.50 USD', $result['content']);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGenerateSkipsProductWithNoResolvableImage(): void
    {
        $this->catalogImageHelper = $this->createMock(CatalogImageHelper::class);
        $this->catalogImageHelper->method('init')->willReturnSelf();
        $this->catalogImageHelper->method('getUrl')->willReturn(null);
        $this->generator = new MetaCatalogFeedGenerator(
            new CatalogFeedProductFetcher($this->productCollectionFactory, $this->catalogImageHelper),
            $this->storeManager,
            $this->storefrontTax(),
            $this->config
        );

        $product = $this->makeProduct('SKU1', 'Product One', 'https://example.test/product-one.html', 19.99, true);

        $this->generator->startFeed(1);
        $this->generator->addProduct($product);
        $result = $this->generator->finishFeed();

        self::assertSame(0, $result['productCount']);
        self::assertStringNotContainsString('SKU1', $result['content']);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGenerateSkipsProductWithZeroOrNegativePrice(): void
    {
        $product = $this->createStub(Product::class);
        $product->method('getSku')->willReturn('SKU1');
        $product->method('getName')->willReturn('Product One');
        $product->method('getProductUrl')->willReturn('https://example.test/product-one.html');
        $product->method('getFinalPrice')->willReturn(0.0);

        $this->generator->startFeed(1);
        $this->generator->addProduct($product);
        $result = $this->generator->finishFeed();

        self::assertSame(0, $result['productCount']);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGenerateSkipsAllProductsWhenNoDefaultBrandConfigured(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('getMetaCatalogFeedDefaultBrand')->willReturn('');

        $generator = new MetaCatalogFeedGenerator(
            new CatalogFeedProductFetcher($this->productCollectionFactory, $this->catalogImageHelper),
            $this->storeManager,
            $this->storefrontTax(),
            $config
        );

        $product = $this->makeProduct('SKU1', 'Product One', 'https://example.test/product-one.html', 19.99, true);

        $generator->startFeed(1);
        $generator->addProduct($product);
        $result = $generator->finishFeed();

        self::assertSame(0, $result['productCount']);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGenerateReturnsHeaderOnlyRowWhenNoProducts(): void
    {
        $this->generator->startFeed(1);
        $result = $this->generator->finishFeed();

        self::assertSame(0, $result['productCount']);
        self::assertSame("id,title,description,availability,condition,price,link,image_link,brand\r\n", $result['content']);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGenerateEscapesFieldsContainingCommasOrQuotes(): void
    {
        $product = $this->makeProduct(
            'SKU1',
            'Product, "One"',
            'https://example.test/product-one.html',
            19.99,
            true
        );

        $this->generator->startFeed(1);
        $this->generator->addProduct($product);
        $result = $this->generator->finishFeed();

        self::assertStringContainsString('"Product, ""One"""', $result['content']);
    }

    private function storefrontTax(float $factor = 1.0): StorefrontTax
    {
        $tax = $this->createStub(StorefrontTax::class);
        $tax->method('apply')->willReturnCallback(
            static fn (Product $product, float $price): float => round($price * $factor, 2)
        );

        return $tax;
    }
}
