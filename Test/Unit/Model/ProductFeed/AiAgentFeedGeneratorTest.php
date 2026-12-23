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
use Ordo\Automation\Model\ProductFeed\AiAgentFeedGenerator;
use Ordo\Automation\Model\ProductFeed\CatalogFeedProductFetcher;
use Ordo\Automation\Model\ProductFeed\StorefrontTax;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

class AiAgentFeedGeneratorTest extends TestCase
{
    private ProductCollectionFactory&\PHPUnit\Framework\MockObject\MockObject $productCollectionFactory;
    private CatalogImageHelper&\PHPUnit\Framework\MockObject\MockObject $catalogImageHelper;
    private StoreManagerInterface $storeManager;
    private Config $config;
    private AiAgentFeedGenerator $generator;

    protected function setUp(): void
    {
        $this->productCollectionFactory = $this->createMock(ProductCollectionFactory::class);
        $this->catalogImageHelper = $this->createMock(CatalogImageHelper::class);
        $this->catalogImageHelper->method('init')->willReturnSelf();
        $this->catalogImageHelper->method('getUrl')->willReturn('https://example.test/media/1.jpg');

        $baseCurrency = $this->createStub(Currency::class);
        $baseCurrency->method('convert')->willReturnCallback(fn (float $price) => $price);

        $store = $this->createStub(Store::class);
        $store->method('getCurrentCurrencyCode')->willReturn('USD');
        $store->method('getBaseCurrency')->willReturn($baseCurrency);
        $this->storeManager = $this->createStub(StoreManagerInterface::class);
        $this->storeManager->method('getStore')->willReturn($store);

        $this->config = $this->createStub(Config::class);

        $this->generator = new AiAgentFeedGenerator(
            new CatalogFeedProductFetcher($this->productCollectionFactory, $this->catalogImageHelper),
            $this->storeManager,
            $this->storefrontTax(),
            $this->config
        );
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetFeedCodeReturnsAiAgent(): void
    {
        self::assertSame('ai_agent', $this->generator->getFeedCode());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetContentTypeReturnsJson(): void
    {
        self::assertSame('application/json; charset=UTF-8', $this->generator->getContentType());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testIsEnabledDelegatesToConfig(): void
    {
        $this->config = $this->createMock(Config::class);
        $this->config->expects(self::once())->method('isAiAgentEnabled')->with(3)->willReturn(true);
        $this->generator = new AiAgentFeedGenerator(
            new CatalogFeedProductFetcher($this->productCollectionFactory, $this->catalogImageHelper),
            $this->storeManager,
            $this->storefrontTax(),
            $this->config
        );

        self::assertTrue($this->generator->isEnabled(3));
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
    public function testGenerateRendersAJsonProductForEachInStockAndOutOfStockProduct(): void
    {
        $inStockProduct = $this->makeProduct('SKU1', 'Product One', 'https://example.test/p1.html', 19.99, true);
        $outOfStockProduct = $this->makeProduct('SKU2', 'Product Two', 'https://example.test/p2.html', 29.5, false);

        $this->generator->startFeed(1);
        $this->generator->addProduct($inStockProduct);
        $this->generator->addProduct($outOfStockProduct);
        $result = $this->generator->finishFeed();
        $decoded = json_decode($result['content'], true);

        self::assertSame(2, $result['productCount']);
        self::assertCount(2, $decoded['products']);
        self::assertSame('SKU1', $decoded['products'][0]['sku']);
        self::assertSame(19.99, $decoded['products'][0]['price']);
        self::assertSame('USD', $decoded['products'][0]['currency']);
        self::assertTrue($decoded['products'][0]['in_stock']);
        self::assertFalse($decoded['products'][1]['in_stock']);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGenerateSkipsProductWithNoResolvableImage(): void
    {
        $this->catalogImageHelper = $this->createMock(CatalogImageHelper::class);
        $this->catalogImageHelper->method('init')->willReturnSelf();
        $this->catalogImageHelper->method('getUrl')->willReturn(null);
        $this->generator = new AiAgentFeedGenerator(
            new CatalogFeedProductFetcher($this->productCollectionFactory, $this->catalogImageHelper),
            $this->storeManager,
            $this->storefrontTax(),
            $this->config
        );

        $product = $this->makeProduct('SKU1', 'Product One', 'https://example.test/p1.html', 19.99, true);

        $this->generator->startFeed(1);
        $this->generator->addProduct($product);
        $result = $this->generator->finishFeed();

        self::assertSame(0, $result['productCount']);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGenerateSkipsProductWithZeroOrNegativePrice(): void
    {
        $product = $this->createStub(Product::class);
        $product->method('getSku')->willReturn('SKU1');
        $product->method('getName')->willReturn('Product One');
        $product->method('getProductUrl')->willReturn('https://example.test/p1.html');
        $product->method('getFinalPrice')->willReturn(0.0);

        $this->generator->startFeed(1);
        $this->generator->addProduct($product);
        $result = $this->generator->finishFeed();

        self::assertSame(0, $result['productCount']);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGenerateReturnsEmptyFeedWhenNoProducts(): void
    {
        $this->generator->startFeed(1);
        $result = $this->generator->finishFeed();

        self::assertSame(0, $result['productCount']);
        self::assertSame(['products' => []], json_decode($result['content'], true));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testItemsAreJoinedByCommasInOrder(): void
    {
        $this->generator->startFeed(1);
        $this->generator->addProduct($this->makeProduct('SKU1', 'One', 'https://example.test/1', 1.0, true, 'a'));
        $this->generator->addProduct($this->makeProduct('SKU2', 'Two', 'https://example.test/2', 2.5, false, 'b'));
        $result = $this->generator->finishFeed();

        self::assertSame(
            '{"products":[{"sku":"SKU1","name":"One","description":"a","url":"https://example.test/1",'
            . '"image_url":"https://example.test/media/1.jpg","price":1,"currency":"USD","in_stock":true},'
            . '{"sku":"SKU2","name":"Two","description":"b","url":"https://example.test/2",'
            . '"image_url":"https://example.test/media/1.jpg","price":2.5,"currency":"USD","in_stock":false}]}',
            $result['content']
        );
        self::assertSame(2, $result['productCount']);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testEmptyFeedIsAnEmptyProductsArray(): void
    {
        $this->generator->startFeed(1);

        self::assertSame(['content' => '{"products":[]}', 'productCount' => 0], $this->generator->finishFeed());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testAProductThatCannotBeEncodedIsSkippedNotTheWholeFeed(): void
    {
        $this->generator->startFeed(1);
        $this->generator->addProduct($this->makeProduct('SKU1', "Bad \xB1 name", 'https://example.test/1', 1.0, true));
        $this->generator->addProduct($this->makeProduct('SKU2', 'Two', 'https://example.test/2', 2.0, true));
        $result = $this->generator->finishFeed();

        self::assertSame(1, $result['productCount']);
        self::assertSame(['SKU2'], array_column(json_decode($result['content'], true)['products'], 'sku'));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testAFeedLargerThanTheInMemoryBufferIsReadBackWhole(): void
    {
        $description = str_repeat('x', 4000);
        $this->generator->startFeed(1);
        for ($i = 1; $i <= 1000; $i++) {
            $this->generator->addProduct(
                $this->makeProduct('SKU' . $i, 'P' . $i, 'https://example.test/' . $i, 1.0, true, $description)
            );
        }
        $result = $this->generator->finishFeed();

        self::assertGreaterThan(2097152, strlen($result['content']));
        $products = json_decode($result['content'], true)['products'];
        self::assertCount(1000, $products);
        self::assertSame('SKU1000', $products[999]['sku']);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testStartFeedStartsAnEmptyFeedForTheNextStore(): void
    {
        $this->generator->startFeed(1);
        $this->generator->addProduct($this->makeProduct('SKU1', 'One', 'https://example.test/1', 1.0, true));
        $this->generator->finishFeed();

        $this->generator->startFeed(2);
        $this->generator->addProduct($this->makeProduct('SKU2', 'Two', 'https://example.test/2', 2.0, true));
        $result = $this->generator->finishFeed();

        self::assertSame(1, $result['productCount']);
        self::assertSame(['SKU2'], array_column(json_decode($result['content'], true)['products'], 'sku'));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testFinishingAFeedThatWasNeverStartedIsAnError(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('startFeed() must be called first.');

        $this->generator->finishFeed();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testAFeedCanOnlyBeFinishedOnce(): void
    {
        $this->generator->startFeed(1);
        $this->generator->finishFeed();

        $this->expectException(\LogicException::class);
        $this->generator->finishFeed();
    }

    /**
     * Regression: getFinalPrice() is base currency, must be converted to the store's display
     * currency before being tagged with that currency code - same reasoning as
     * GoogleMerchantFeedGeneratorTest::testGenerateConvertsBasePriceToDisplayCurrencyBeforeEmitting().
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testGenerateConvertsBasePriceToDisplayCurrencyBeforeEmitting(): void
    {
        $baseCurrency = $this->createStub(Currency::class);
        $baseCurrency->method('convert')->willReturnCallback(
            fn (float $price, string $toCurrency) => $toCurrency === 'EUR' ? $price * 0.9 : $price
        );

        $store = $this->createStub(Store::class);
        $store->method('getCurrentCurrencyCode')->willReturn('EUR');
        $store->method('getBaseCurrency')->willReturn($baseCurrency);
        $this->storeManager = $this->createStub(StoreManagerInterface::class);
        $this->storeManager->method('getStore')->willReturn($store);

        $this->generator = new AiAgentFeedGenerator(
            new CatalogFeedProductFetcher($this->productCollectionFactory, $this->catalogImageHelper),
            $this->storeManager,
            $this->storefrontTax(),
            $this->config
        );

        $product = $this->makeProduct('SKU1', 'Product One', 'https://example.test/p1.html', 100.0, true);

        $this->generator->startFeed(1);
        $this->generator->addProduct($product);
        $result = $this->generator->finishFeed();
        $decoded = json_decode($result['content'], true);

        self::assertSame(90.0, (float) $decoded['products'][0]['price']);
        self::assertSame('EUR', $decoded['products'][0]['currency']);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testThePriceIsTheOneTheStorefrontShows(): void
    {
        $this->generator = new AiAgentFeedGenerator(
            new CatalogFeedProductFetcher($this->productCollectionFactory, $this->catalogImageHelper),
            $this->storeManager,
            $this->storefrontTax(1.23),
            $this->config
        );
        $product = $this->makeProduct('SKU1', 'Product One', 'https://example.test/one.html', 100.0, true);

        $this->generator->startFeed(1);
        $this->generator->addProduct($product);

        self::assertStringContainsString('"price":123', $this->generator->finishFeed()['content']);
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
