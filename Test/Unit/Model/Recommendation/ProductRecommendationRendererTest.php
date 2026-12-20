<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\Recommendation;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Framework\Escaper;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Pricing\Helper\Data as PricingHelper;
use Ordo\Automation\Model\Recommendation\ProductRecommendationRenderer;
use Ordo\Automation\Model\Recommendation\RenderedProductIds;
use PHPUnit\Framework\TestCase;

class ProductRecommendationRendererTest extends TestCase
{
    private ProductRepositoryInterface $productRepository;
    private Escaper $escaper;
    private PricingHelper $pricingHelper;
    private RenderedProductIds $renderedProductIds;

    protected function setUp(): void
    {
        $this->productRepository = $this->createStub(ProductRepositoryInterface::class);
        $this->escaper = new Escaper();
        $this->renderedProductIds = new RenderedProductIds();
        $this->pricingHelper = $this->createStub(PricingHelper::class);
        $this->pricingHelper->method('currency')->willReturnCallback(
            static fn (float $amount) => '$' . number_format($amount, 2)
        );
    }

    private function makeRenderer(): ProductRecommendationRenderer
    {
        return new ProductRecommendationRenderer(
            $this->productRepository,
            $this->escaper,
            $this->pricingHelper,
            $this->renderedProductIds
        );
    }

    public function testReturnsEmptyStringForEmptySkuList(): void
    {
        $productRepository = $this->createMock(ProductRepositoryInterface::class);
        $productRepository->expects(self::never())->method('get');
        $this->productRepository = $productRepository;

        self::assertSame('', $this->makeRenderer()->renderHtml([]));
    }

    public function testSkipsSkuThatFailsToResolve(): void
    {
        $this->productRepository->method('get')->willThrowException(
            new NoSuchEntityException(__('No such product'))
        );

        self::assertSame('', $this->makeRenderer()->renderHtml(['MISSING-SKU']));
    }

    public function testEscapesProductNameAndFormatsPrice(): void
    {
        $product = $this->createStub(Product::class);
        $product->method('getName')->willReturn('<b>Widget</b> & Co');
        $product->method('getProductUrl')->willReturn('https://example.com/widget.html');
        $product->method('getFinalPrice')->willReturn(19.99);

        $this->productRepository->method('get')->willReturn($product);

        $html = $this->makeRenderer()->renderHtml(['SKU-1']);

        self::assertStringNotContainsString('<b>Widget</b>', $html);
        self::assertStringContainsString('&lt;b&gt;Widget&lt;/b&gt; &amp; Co', $html);
        self::assertStringContainsString('https://example.com/widget.html', $html);
        self::assertStringContainsString('$19.99', $html);
    }

    public function testReturnsEmptyStringWhenEveryProductFailsToResolve(): void
    {
        $this->productRepository->method('get')->willThrowException(
            new NoSuchEntityException(__('No such product'))
        );

        self::assertSame('', $this->makeRenderer()->renderHtml(['SKU-1', 'SKU-2']));
    }

    public function testUsesCustomHeadingWhenProvided(): void
    {
        $product = $this->createStub(Product::class);
        $product->method('getName')->willReturn('Widget');
        $product->method('getProductUrl')->willReturn('https://example.com/widget.html');
        $product->method('getFinalPrice')->willReturn(19.99);

        $this->productRepository->method('get')->willReturn($product);

        $html = $this->makeRenderer()->renderHtml(['SKU-1'], 'New Arrivals');

        self::assertStringContainsString('New Arrivals', $html);
        self::assertStringNotContainsString('Recommended for you', $html);
    }

    public function testRenderTextReturnsEmptyStringForEmptySkuList(): void
    {
        $productRepository = $this->createMock(ProductRepositoryInterface::class);
        $productRepository->expects(self::never())->method('get');
        $this->productRepository = $productRepository;

        self::assertSame('', $this->makeRenderer()->renderText([]));
    }

    public function testRenderTextReturnsEmptyStringWhenEveryProductFailsToResolve(): void
    {
        $this->productRepository->method('get')->willThrowException(
            new NoSuchEntityException(__('No such product'))
        );

        self::assertSame('', $this->makeRenderer()->renderText(['SKU-1', 'SKU-2']));
    }

    public function testRenderTextSkipsUnresolvableSkusAndRendersOneLinePerProduct(): void
    {
        $widget = $this->createStub(Product::class);
        $widget->method('getName')->willReturn('Widget');
        $widget->method('getFinalPrice')->willReturn(19.99);

        $gadget = $this->createStub(Product::class);
        $gadget->method('getName')->willReturn('Gadget');
        $gadget->method('getFinalPrice')->willReturn(9.5);

        $this->productRepository->method('get')->willReturnCallback(
            fn (string $sku) => match ($sku) {
                'SKU-1' => $widget,
                'SKU-3' => $gadget,
                default => throw new NoSuchEntityException(__('No such product')),
            }
        );

        $text = $this->makeRenderer()->renderText(['SKU-1', 'MISSING-SKU', 'SKU-3']);

        self::assertSame("Recommended for you\nWidget - \$19.99\nGadget - \$9.50", $text);
    }

    public function testRenderTextUsesCustomHeadingWhenProvided(): void
    {
        $product = $this->createStub(Product::class);
        $product->method('getName')->willReturn('Widget');
        $product->method('getFinalPrice')->willReturn(19.99);

        $this->productRepository->method('get')->willReturn($product);

        $text = $this->makeRenderer()->renderText(['SKU-1'], 'New Arrivals');

        self::assertStringStartsWith('New Arrivals' . "\n", $text);
        self::assertStringNotContainsString('Recommended for you', $text);
    }

    /**
     * render() is what AddProductRecommendations uses for one send: both versions from one load
     * per product, bypassing the product repository's own in-process cache so a long-lived queue
     * consumer always emails the current price.
     */
    public function testRenderLoadsEachProductOnceFreshAndReturnsBothVersions(): void
    {
        $widget = $this->createStub(Product::class);
        $widget->method('getName')->willReturn('Widget');
        $widget->method('getProductUrl')->willReturn('https://example.com/widget.html');
        $widget->method('getFinalPrice')->willReturn(19.99);

        $productRepository = $this->createMock(ProductRepositoryInterface::class);
        $productRepository->expects(self::exactly(2))->method('get')
            ->willReturnCallback(static function (string $sku, bool $editMode, $storeId, bool $forceReload) use ($widget) {
                self::assertSame([false, null, true], [$editMode, $storeId, $forceReload]);
                return $sku === 'SKU-1' ? $widget : throw new NoSuchEntityException(__('No such product'));
            });
        $this->productRepository = $productRepository;

        $rendered = $this->makeRenderer()->render(['SKU-1', 'MISSING'], 'Picks');

        self::assertSame(
            '<table role="presentation" width="100%" cellpadding="0" cellspacing="0">'
            . '<tr class="recommended-products"><td>'
            . '<p style="font-weight:bold;margin:0 0 10px;">Picks</p>'
            . '<table role="presentation" cellpadding="0" cellspacing="0"><tr>'
            . '<td style="padding:10px;text-align:center;">'
            . '<a href="https://example.com/widget.html" style="text-decoration:none;color:#333333;">'
            . '<p style="margin:0 0 5px;">Widget</p><p style="margin:0;font-weight:bold;">$19.99</p></a></td>'
            . '</tr></table></td></tr></table>',
            $rendered['html']
        );
        self::assertSame("Picks\nWidget - $19.99", $rendered['text']);
    }

    public function testRenderOfNothingResolvableIsEmpty(): void
    {
        $this->productRepository->method('get')->willThrowException(new NoSuchEntityException(__('No such product')));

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
        $productRepository = $this->createStub(ProductRepositoryInterface::class);
        $productRepository->method('get')->willReturnCallback(function () use (&$prices) {
            $product = $this->createStub(Product::class);
            $product->method('getName')->willReturn('Widget');
            $product->method('getFinalPrice')->willReturn(array_shift($prices));
            return $product;
        });
        $this->productRepository = $productRepository;

        $renderer = $this->makeRenderer();
        self::assertSame("Recommended for you\nWidget - $10.00", $renderer->renderText(['SKU-1']));
        self::assertSame("Recommended for you\nWidget - $12.50", $renderer->renderText(['SKU-1']));
    }

    public function testRenderTextContainsNoHtmlMarkup(): void
    {
        $product = $this->createStub(Product::class);
        $product->method('getName')->willReturn('<b>Widget</b> & Co');
        $product->method('getFinalPrice')->willReturn(19.99);

        $this->productRepository->method('get')->willReturn($product);

        $text = $this->makeRenderer()->renderText(['SKU-1']);

        self::assertStringContainsString('<b>Widget</b> & Co', $text);
        self::assertStringNotContainsString('<table', $text);
        self::assertStringNotContainsString('&lt;', $text);
    }

    public function testReportsTheIdOfEveryRenderedProductOnceWhileRecording(): void
    {
        $byId = [];
        foreach ([7 => 'A', 9 => 'B'] as $id => $sku) {
            $product = $this->createStub(Product::class);
            $product->method('getId')->willReturn((string) $id);
            $product->method('getName')->willReturn($sku);
            $product->method('getFinalPrice')->willReturn(1.0);
            $byId[$sku] = $product;
        }
        $this->productRepository->method('get')->willReturnCallback(
            static function (string $sku) use ($byId): Product {
                return $byId[$sku] ?? throw new NoSuchEntityException(__('No such product'));
            }
        );

        $this->renderedProductIds->begin();
        $this->makeRenderer()->renderHtml(['A', 'MISSING', 'B', 'A']);

        self::assertSame([7, 9], $this->renderedProductIds->end());
    }
}
