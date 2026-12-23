<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\ProductFeed;

use Magento\Catalog\Model\Product;
use Magento\Directory\Model\Currency;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Ordo\Automation\Api\ProductFeed\FeedGeneratorInterface;

/**
 * Shared by GoogleMerchantFeedGenerator/MetaCatalogFeedGenerator/AiAgentFeedGenerator - found
 * during a full-repo /simplify sweep: all three resolved the same store/currency scope in
 * startFeed(), accumulated one item per addProduct() call the same way, and rejected a product
 * missing the same required fields (sku, name, url, a positive price, a resolvable image) before
 * ever reaching their own format-specific rendering. Only finishFeed() (XML/CSV/JSON) and the
 * format-specific fields themselves (Google's g: tags, Meta's required brand, the AI agent's
 * plain field names) differ enough to stay per-subclass.
 *
 * Each item is rendered to its final text as it is added and written to a temporary buffer that
 * keeps BUFFER_MEMORY_BYTES in memory and spills the rest to a temp file, so a walk over a large
 * catalogue does not hold every item of every enabled feed in PHP arrays at once. finishFeed()
 * reads the buffer back once, for the single database write.
 */
abstract class AbstractProductFeedGenerator implements FeedGeneratorInterface
{
    protected int $storeId = 0;
    // The concrete Store, not StoreInterface - getCurrentCurrencyCode()/getBaseUrl() aren't
    // declared on the interface, only the concrete model.
    protected Store $store;
    protected string $currencyCode = '';
    protected Currency $baseCurrency;
    private const int BUFFER_MEMORY_BYTES = 2097152;

    private ?\SplTempFileObject $buffer = null;

    private int $productCount = 0;

    public function __construct(
        protected readonly CatalogFeedProductFetcher $productFetcher,
        private readonly StoreManagerInterface $storeManager,
        private readonly StorefrontTax $storefrontTax
    ) {
    }

    public function startFeed(int $storeId): void
    {
        $this->storeId = $storeId;
        /** @var Store $store getCurrentCurrencyCode()/getBaseUrl() aren't declared on
         *  StoreInterface, only the concrete Store model — same real-world usage as core's own
         *  currency-formatting code throughout Magento. */
        $store = $this->storeManager->getStore($storeId);
        $this->store = $store;
        $this->currencyCode = $store->getCurrentCurrencyCode();
        $this->baseCurrency = $store->getBaseCurrency();
        $this->buffer = new \SplTempFileObject(self::BUFFER_MEMORY_BYTES);
        $this->productCount = 0;
    }

    public function addProduct(Product $product): void
    {
        $item = $this->renderItem($product);
        if ($item === null) {
            return;
        }

        $this->buffer()->fwrite(($this->productCount > 0 ? $this->itemSeparator() : '') . $item);
        $this->productCount++;
    }

    /**
     * One rendered item/row as the exact text it takes in the feed, or null to skip the product
     * - called once per addProduct(), after startFeed() has already resolved $this->store/
     * $currencyCode/$baseCurrency for the batch.
     */
    abstract protected function renderItem(Product $product): ?string;

    /**
     * Written between two items (not before the first) - e.g. the comma of a JSON array.
     */
    protected function itemSeparator(): string
    {
        return '';
    }

    protected function productCount(): int
    {
        return $this->productCount;
    }

    /**
     * Every item added since startFeed(), in order and joined by itemSeparator(). Releases the
     * buffer: call once, from finishFeed().
     */
    protected function renderedItems(): string
    {
        $buffer = $this->buffer();
        $this->buffer = null;
        $size = $buffer->ftell();
        if ($size === false || $size === 0) {
            return '';
        }

        $buffer->rewind();

        return (string) $buffer->fread($size);
    }

    private function buffer(): \SplTempFileObject
    {
        return $this->buffer ?? throw new \LogicException('startFeed() must be called first.');
    }

    /**
     * The validation and field extraction every format applies identically before its own
     * rendering: sku/name/url/a positive price are required, as is a resolvable image (Google
     * Merchant Center/Meta Commerce Manager both reject/ignore items missing their own
     * price/image field, and the AI agent feed has no reason to list a product with no usable
     * image either) - null means this product must be skipped, not emitted with a blank
     * required field. $price is already converted from currentPrice()'s base currency to the
     * store's display currency.
     *
     * @return array{
     *     sku: string, name: string, url: string, description: string, inStock: bool,
     *     imageUrl: string, price: float
     * }|null
     */
    protected function extractCommonFields(Product $product): ?array
    {
        $sku = (string) $product->getSku();
        $name = (string) $product->getName();
        $url = (string) $product->getProductUrl();
        $price = $this->currentPrice($product);

        if ($sku === '' || $name === '' || $url === '' || $price <= 0) {
            return null;
        }

        $imageUrl = $this->productFetcher->getImageUrl($product);
        if ($imageUrl === null) {
            return null;
        }

        return [
            'sku' => $sku,
            'name' => $name,
            'url' => $url,
            'description' => (string) $product->getData('description'),
            'inStock' => (bool) $product->getData('is_in_stock'),
            'imageUrl' => $imageUrl,
            'price' => (float) $this->baseCurrency->convert(
                $this->storefrontTax->apply($product, $price, $this->store),
                $this->currencyCode
            ),
        ];
    }

    /**
     * The price a guest sees in the store, with sale prices and catalog price rules. It comes from
     * the price index the product collection joins (min_price for products priced by their
     * variants): getFinalPrice() works it out again from attributes the feed does not load and,
     * in cron, without catalog price rules, so the feed showed the regular price. It still decides
     * whether the product has a price of its own at all.
     */
    private function currentPrice(Product $product): float
    {
        // Read first: getFinalPrice() overwrites the indexed value.
        $indexed = array_filter(
            [$product->getData('final_price'), $product->getData('min_price')],
            static fn (mixed $price): bool => is_numeric($price) && $price > 0
        );
        $calculated = (float) $product->getFinalPrice();

        return $calculated > 0 && $indexed !== [] ? (float) reset($indexed) : $calculated;
    }
}
