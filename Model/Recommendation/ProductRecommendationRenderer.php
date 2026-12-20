<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Recommendation;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Framework\Escaper;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Pricing\Helper\Data as PricingHelper;

/**
 * Turns a list of SKUs into an inline-styled HTML fragment ("recommended for you" grid) suitable
 * for embedding straight into a campaign email body via {{var recommended_products_html|raw}} —
 * email HTML must be table-based with inline styles (no external CSS, no flexbox/grid), matching
 * this module's other shipped templates (see view/frontend/email/campaign_generic.html).
 *
 * Keeps nothing between calls: it runs inside the long-lived campaign queue consumer, where a
 * product cache shared across messages grew with every distinct sku ever recommended and kept
 * sending the price a product had when the consumer first loaded it. Products are loaded fresh
 * (bypassing the product repository's own in-process cache) on every call; render() gives a
 * caller that needs both the HTML and the text version one load per product.
 *
 * Every product it renders is reported to RenderedProductIds (a no-op unless a storefront block
 * asked for it), for page cache tags.
 */
class ProductRecommendationRenderer
{
    public function __construct(
        private readonly ProductRepositoryInterface $productRepository,
        private readonly Escaper $escaper,
        private readonly PricingHelper $pricingHelper,
        private readonly RenderedProductIds $renderedProductIds
    ) {
    }

    /**
     * @param string[] $skus
     * @param string $heading Section heading text — the default is byte-identical to this
     *   method's original hardcoded text, so Model\Campaign\Action\AddProductRecommendations
     *   (which never passes this argument) renders exactly as before. Model\ContentBlock\
     *   Producer\ProductFeedProducer passes a different heading (e.g. "New Arrivals") since a
     *   product-feed content block isn't necessarily a personalized recommendation.
     */
    public function renderHtml(array $skus, string $heading = 'Recommended for you'): string
    {
        return $this->htmlFor($this->loadProducts($skus), $heading);
    }

    /**
     * Plain-text equivalent of renderHtml() — for channels that can't render HTML (SMS, Push
     * notification body; WhatsApp's own template mechanism can't accept this at all, see
     * Model\Campaign\Action\SendWhatsApp's own docblock on why). One line per product
     * ("Name - $Price"), heading first, blank between heading and list — no HTML/markup at all.
     *
     * @param string[] $skus
     * @param string $heading Same role as renderHtml()'s own $heading param.
     */
    public function renderText(array $skus, string $heading = 'Recommended for you'): string
    {
        return $this->textFor($this->loadProducts($skus), $heading);
    }

    /**
     * Both renderHtml() and renderText() for the same skus, loading each product once.
     *
     * @param string[] $skus
     * @return array{html: string, text: string}
     */
    public function render(array $skus, string $heading = 'Recommended for you'): array
    {
        $products = $this->loadProducts($skus);

        return ['html' => $this->htmlFor($products, $heading), 'text' => $this->textFor($products, $heading)];
    }

    /**
     * @param Product[] $products
     */
    private function htmlFor(array $products, string $heading): string
    {
        if ($products === []) {
            return '';
        }

        $cells = array_map($this->renderProductCell(...), $products);

        return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0">'
            . '<tr class="recommended-products"><td>'
            . '<p style="font-weight:bold;margin:0 0 10px;">' . $this->escaper->escapeHtml($heading) . '</p>'
            . '<table role="presentation" cellpadding="0" cellspacing="0"><tr>'
            . implode('', $cells)
            . '</tr></table>'
            . '</td></tr></table>';
    }

    /**
     * @param Product[] $products
     */
    private function textFor(array $products, string $heading): string
    {
        if ($products === []) {
            return '';
        }

        $lines = array_map(
            fn (Product $product): string => $product->getName() . ' - '
                . $this->pricingHelper->currency($product->getFinalPrice(), true, false),
            $products
        );

        return $heading . "\n" . implode("\n", $lines);
    }

    /**
     * The products the skus resolve to, in sku order, without the ones that don't resolve.
     *
     * @param string[] $skus
     * @return Product[]
     */
    private function loadProducts(array $skus): array
    {
        $products = [];
        foreach ($skus as $sku) {
            $product = $this->loadProduct($sku);
            if ($product instanceof Product) {
                $products[] = $product;
                $this->renderedProductIds->record((int) $product->getId());
            }
        }

        return $products;
    }

    /**
     * A sku that no longer resolves to a product (deleted/disabled between recommendation-compute
     * time and email-send time) is skipped silently — same handling FreeGiftManagement::
     * addGiftItem relies on ProductRepositoryInterface::get() for; a stale sku in someone's
     * recommendation list isn't an error condition worth logging.
     */
    private function loadProduct(string $sku): ?Product
    {
        try {
            /** @var Product $product ProductRepositoryInterface::get() always returns the
             *  concrete Product model in practice — only its interface is declared. */
            $product = $this->productRepository->get($sku, false, null, true);
        } catch (NoSuchEntityException) {
            return null;
        }

        return $product;
    }

    private function renderProductCell(Product $product): string
    {
        $name = $this->escaper->escapeHtml($product->getName());
        $url = $this->escaper->escapeHtml((string) $product->getProductUrl());
        $price = $this->escaper->escapeHtml(
            (string) $this->pricingHelper->currency($product->getFinalPrice(), true, false)
        );

        return '<td style="padding:10px;text-align:center;">'
            . '<a href="' . $url . '" style="text-decoration:none;color:#333333;">'
            . '<p style="margin:0 0 5px;">' . $name . '</p>'
            . '<p style="margin:0;font-weight:bold;">' . $price . '</p>'
            . '</a></td>';
    }
}
