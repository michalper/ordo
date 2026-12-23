<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\Recommendation;

use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ResourceModel\Product\Collection as ProductCollection;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory as ProductCollectionFactory;
use Magento\Framework\Escaper;
use Magento\Framework\Pricing\Amount\AmountInterface;
use Magento\Framework\Pricing\Price\PriceInterface;
use Magento\Framework\Pricing\PriceCurrencyInterface;
use Magento\Framework\Pricing\PriceInfoInterface;
use Ordo\Automation\Model\Recommendation\ProductRecommendationRenderer;
use Ordo\Automation\Model\Recommendation\RenderedProductIds;
use PHPUnit\Framework\TestCase;

class ProductRecommendationRendererTest extends TestCase
{
    /**
     * The catalog the fake collection reads from, by SKU. A closure is called on every load, so a
     * test can hand out a fresh product (a new price) per load.
     *
     * @var array<string, Product|\Closure(): Product>
     */
    private array $catalog = [];
    /** @var list<array{select: mixed, filter: mixed, urlRewrite: bool}> what each collection load asked for */
    private array $loads = [];
    private Escaper $escaper;
    private PriceCurrencyInterface $priceCurrency;
    private RenderedProductIds $renderedProductIds;

    protected function setUp(): void
    {
        $this->escaper = new Escaper();
        $this->renderedProductIds = new RenderedProductIds();
        $this->priceCurrency = $this->createStub(PriceCurrencyInterface::class);
        $this->priceCurrency->method('format')->willReturnCallback(
            static fn (float $amount, bool $inTag): string => ($inTag ? '<span>' : '') . '$' . number_format($amount, 2)
        );
    }

    private function makeRenderer(): ProductRecommendationRenderer
    {
        $factory = $this->createStub(ProductCollectionFactory::class);
        $factory->method('create')->willReturnCallback(fn (): ProductCollection => $this->makeCollection());

        return new ProductRecommendationRenderer(
            $factory,
            $this->escaper,
            $this->priceCurrency,
            $this->renderedProductIds
        );
    }

    /**
     * A collection that returns the catalog products whose SKU is in the `sku IN (...)` filter,
     * case-insensitively like MySQL.
     */
    private function makeCollection(): ProductCollection
    {
        $index = count($this->loads);
        $this->loads[$index] = ['select' => null, 'filter' => null, 'urlRewrite' => false];
        $collection = $this->createStub(ProductCollection::class);
        $collection->method('addAttributeToSelect')->willReturnCallback(
            function (mixed $attributes) use ($index, $collection): ProductCollection {
                $this->loads[$index]['select'] = $attributes;
                return $collection;
            }
        );
        $collection->method('addAttributeToFilter')->willReturnCallback(
            function (mixed $attribute, mixed $condition) use ($index, $collection): ProductCollection {
                $this->loads[$index]['filter'] = [$attribute, $condition];
                return $collection;
            }
        );
        $collection->method('addUrlRewrite')->willReturnCallback(
            function () use ($index, $collection): ProductCollection {
                $this->loads[$index]['urlRewrite'] = true;
                return $collection;
            }
        );
        $collection->method('getIterator')->willReturnCallback(function () use ($index): \ArrayIterator {
            $wanted = array_map('strtolower', (array) ($this->loads[$index]['filter'][1]['in'] ?? []));
            $found = [];
            foreach ($this->catalog as $sku => $product) {
                if (in_array(strtolower((string) $sku), $wanted, true)) {
                    $found[] = $product instanceof \Closure ? $product() : $product;
                }
            }
            return new \ArrayIterator($found);
        });

        return $collection;
    }

    private function product(string $sku, string $name, float $price, string $url = '', int $id = 0): Product
    {
        $product = $this->createStub(Product::class);
        $product->method('getSku')->willReturn($sku);
        $product->method('getId')->willReturn((string) $id);
        $product->method('getName')->willReturn($name);
        $product->method('getProductUrl')->willReturn($url);
        $amount = $this->createStub(AmountInterface::class);
        $amount->method('getValue')->willReturn($price);
        $finalPrice = $this->createStub(PriceInterface::class);
        $finalPrice->method('getAmount')->willReturn($amount);
        $priceInfo = $this->createStub(PriceInfoInterface::class);
        $priceInfo->method('getPrice')->willReturnMap([['final_price', $finalPrice]]);
        $product->method('getPriceInfo')->willReturn($priceInfo);

        return $product;
    }

    public function testReturnsEmptyStringForEmptySkuList(): void
    {
        self::assertSame('', $this->makeRenderer()->renderHtml([]));
        self::assertSame([], $this->loads, 'no collection load for nothing');
    }

    public function testSkipsSkuThatFailsToResolve(): void
    {
        self::assertSame('', $this->makeRenderer()->renderHtml(['MISSING-SKU']));
    }

    public function testEscapesProductNameAndFormatsPrice(): void
    {
        $this->catalog['SKU-1'] = $this->product(
            'SKU-1',
            '<b>Widget</b> & Co',
            19.99,
            'https://example.com/widget.html'
        );

        $html = $this->makeRenderer()->renderHtml(['SKU-1']);

        self::assertStringNotContainsString('<b>Widget</b>', $html);
        self::assertStringContainsString('&lt;b&gt;Widget&lt;/b&gt; &amp; Co', $html);
        self::assertStringContainsString('https://example.com/widget.html', $html);
        self::assertStringContainsString('$19.99', $html);
    }

    public function testReturnsEmptyStringWhenEveryProductFailsToResolve(): void
    {
        self::assertSame('', $this->makeRenderer()->renderHtml(['SKU-1', 'SKU-2']));
    }

    public function testUsesCustomHeadingWhenProvided(): void
    {
        $this->catalog['SKU-1'] = $this->product('SKU-1', 'Widget', 19.99, 'https://example.com/widget.html');

        $html = $this->makeRenderer()->renderHtml(['SKU-1'], 'New Arrivals');

        self::assertStringContainsString('New Arrivals', $html);
        self::assertStringNotContainsString('Recommended for you', $html);
    }

    public function testRenderTextReturnsEmptyStringForEmptySkuList(): void
    {
        self::assertSame('', $this->makeRenderer()->renderText([]));
        self::assertSame([], $this->loads);
    }

    public function testRenderTextReturnsEmptyStringWhenEveryProductFailsToResolve(): void
    {
        self::assertSame('', $this->makeRenderer()->renderText(['SKU-1', 'SKU-2']));
    }

    public function testRenderTextSkipsUnresolvableSkusAndRendersOneLinePerProduct(): void
    {
        $this->catalog['SKU-1'] = $this->product('SKU-1', 'Widget', 19.99);
        $this->catalog['SKU-3'] = $this->product('SKU-3', 'Gadget', 9.5);

        $text = $this->makeRenderer()->renderText(['SKU-1', 'MISSING-SKU', 'SKU-3']);

        self::assertSame("Recommended for you\nWidget - \$19.99\nGadget - \$9.50", $text);
    }

    public function testRenderTextUsesCustomHeadingWhenProvided(): void
    {
        $this->catalog['SKU-1'] = $this->product('SKU-1', 'Widget', 19.99);

        $text = $this->makeRenderer()->renderText(['SKU-1'], 'New Arrivals');

        self::assertStringStartsWith('New Arrivals' . "\n", $text);
        self::assertStringNotContainsString('Recommended for you', $text);
    }

    /**
     * render() is what AddProductRecommendations uses for one send: both versions from one
     * collection load with only the attributes the grid needs, product URLs from the URL rewrites.
     */
    public function testRenderLoadsAllProductsInOneCollectionAndReturnsBothVersions(): void
    {
        $this->catalog['SKU-1'] = $this->product('SKU-1', 'Widget', 19.99, 'https://example.com/widget.html');

        $rendered = $this->makeRenderer()->render(['SKU-1', 'MISSING', 'SKU-1'], 'Picks');

        self::assertSame([[
            'select' => [
                'name', 'price', 'special_price', 'special_from_date', 'special_to_date', 'tax_class_id', 'url_key',
            ],
            'filter' => ['sku', ['in' => ['SKU-1', 'MISSING']]],
            'urlRewrite' => true,
        ]], $this->loads);
        $cell = '<td style="padding:10px;text-align:center;">'
            . '<a href="https://example.com/widget.html" style="text-decoration:none;color:#333333;">'
            . '<p style="margin:0 0 5px;">Widget</p><p style="margin:0;font-weight:bold;">$19.99</p></a></td>';
        self::assertSame(
            '<table role="presentation" width="100%" cellpadding="0" cellspacing="0">'
            . '<tr class="recommended-products"><td>'
            . '<p style="font-weight:bold;margin:0 0 10px;">Picks</p>'
            . '<table role="presentation" cellpadding="0" cellspacing="0"><tr>'
            . $cell . $cell
            . '</tr></table></td></tr></table>',
            $rendered['html']
        );
        self::assertSame("Picks\nWidget - $19.99\nWidget - $19.99", $rendered['text']);
    }

    /** The grid keeps the order of the recommendation list, not the order the database returns. */
    public function testProductsKeepTheSkuOrderAndMatchSkusCaseInsensitively(): void
    {
        $this->catalog['b'] = $this->product('b', 'Bee', 2.0);
        $this->catalog['A'] = $this->product('A', 'Ay', 1.0);

        self::assertSame(
            "Recommended for you\nBee - $2.00\nAy - $1.00",
            $this->makeRenderer()->renderText(['B', 'a'])
        );
    }

    public function testRenderOfNothingResolvableIsEmpty(): void
    {
        self::assertSame(['html' => '', 'text' => ''], $this->makeRenderer()->render(['MISSING']));
    }

    /**
     * Nothing is kept between calls (the old per-instance cache grew without bound in the queue
     * consumer and kept stale prices): a second call loads the product again and shows its
     * current price.
     */
    public function testEachCallShowsTheCurrentPrice(): void
    {
        $prices = [10.0, 12.5];
        $this->catalog['SKU-1'] = function () use (&$prices): Product {
            return $this->product('SKU-1', 'Widget', (float) array_shift($prices));
        };

        $renderer = $this->makeRenderer();
        self::assertSame("Recommended for you\nWidget - $10.00", $renderer->renderText(['SKU-1']));
        self::assertSame("Recommended for you\nWidget - $12.50", $renderer->renderText(['SKU-1']));
        self::assertCount(2, $this->loads);
    }

    public function testRenderTextContainsNoHtmlMarkup(): void
    {
        $this->catalog['SKU-1'] = $this->product('SKU-1', '<b>Widget</b> & Co', 19.99);

        $text = $this->makeRenderer()->renderText(['SKU-1']);

        self::assertStringContainsString('<b>Widget</b> & Co', $text);
        self::assertStringNotContainsString('<table', $text);
        self::assertStringNotContainsString('&lt;', $text);
    }

    public function testReportsTheIdOfEveryRenderedProductOnceWhileRecording(): void
    {
        $this->catalog['A'] = $this->product('A', 'A', 1.0, '', 7);
        $this->catalog['B'] = $this->product('B', 'B', 1.0, '', 9);

        $this->renderedProductIds->begin();
        $this->makeRenderer()->renderHtml(['A', 'MISSING', 'B', 'A']);

        self::assertSame([7, 9], $this->renderedProductIds->end());
    }
}
