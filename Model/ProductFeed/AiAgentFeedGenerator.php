<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\ProductFeed;

use Magento\Catalog\Model\Product;
use Magento\Store\Model\StoreManagerInterface;
use Ordo\Automation\Helper\Config;

/**
 * Builds a JSON product feed shaped for autonomous AI shopping agents rather than a specific
 * shopping-channel platform (contrast GoogleMerchantFeedGenerator/MetaCatalogFeedGenerator, which
 * follow those platforms' own field-naming conventions) - a flat array of objects with plain,
 * machine-readable field names (sku, name, price, currency, in_stock, url, image_url) an agent
 * can parse without knowing Google's/Meta's feed dialects. Advertised at
 * "/.well-known/ai-plugin.json" (Controller\WellKnown\AiPluginManifest) alongside this feed's own
 * URL, gated behind the same Config::isAiAgentEnabled() toggle.
 *
 * Same scope and skip-if-missing-a-required-field rule as the other two formats, shared via
 * AbstractProductFeedGenerator.
 */
class AiAgentFeedGenerator extends AbstractProductFeedGenerator
{
    public const string FEED_CODE = 'ai_agent';

    public function __construct(
        CatalogFeedProductFetcher $productFetcher,
        StoreManagerInterface $storeManager,
        StorefrontTax $storefrontTax,
        private readonly Config $config
    ) {
        parent::__construct($productFetcher, $storeManager, $storefrontTax);
    }

    public function getFeedCode(): string
    {
        return self::FEED_CODE;
    }

    public function getContentType(): string
    {
        return 'application/json; charset=UTF-8';
    }

    public function isEnabled(int $storeId): bool
    {
        return $this->config->isAiAgentEnabled($storeId);
    }

    public function finishFeed(): array
    {
        return [
            'content' => '{"products":[' . $this->renderedItems() . ']}',
            'productCount' => $this->productCount(),
        ];
    }

    protected function itemSeparator(): string
    {
        return ',';
    }

    /**
     * One product as a JSON object - the elements of the feed's "products" array. A product
     * whose values cannot be encoded (invalid UTF-8) is skipped instead of breaking the whole
     * feed.
     */
    protected function renderItem(Product $product): ?string
    {
        $fields = $this->extractCommonFields($product);
        if ($fields === null) {
            return null;
        }

        $json = json_encode([
            'sku' => $fields['sku'],
            'name' => $fields['name'],
            'description' => $fields['description'],
            'url' => $fields['url'],
            'image_url' => $fields['imageUrl'],
            'price' => round($fields['price'], 2),
            'currency' => $this->currencyCode,
            'in_stock' => $fields['inStock'],
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return $json === false ? null : $json;
    }
}
