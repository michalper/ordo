<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\ProductFeed;

use Magento\Catalog\Helper\Data as CatalogHelper;
use Magento\Catalog\Model\Product;
use Magento\Store\Model\Store;
use Magento\Tax\Model\Config as TaxConfig;

/**
 * The price index keeps prices as the merchant typed them, with or without tax. The storefront shows
 * them the way "Display Product Prices In Catalog" says, and a price feed has to match the page it
 * links to. A store that shows both prices gives the one with tax, the price a shopper pays.
 */
class StorefrontTax
{
    /** Large enough to keep the precision of the rate. */
    private const float SAMPLE_PRICE = 1000000.0;

    /** @var array<string, float> store and tax class => what to multiply an indexed price by */
    private array $factors = [];

    public function __construct(
        private readonly CatalogHelper $catalogHelper,
        private readonly TaxConfig $taxConfig
    ) {
    }

    public function apply(Product $product, float $price, Store $store): float
    {
        return round($price * $this->factor($product, $store), 2);
    }

    /**
     * Tax is a percentage, so Magento's own calculation (a few objects and queries) runs once per tax
     * class instead of once per product of the catalog.
     */
    private function factor(Product $product, Store $store): float
    {
        $taxClassId = $product->getData('tax_class_id');
        $key = $store->getId() . '-' . (is_numeric($taxClassId) ? (int) $taxClassId : 0);

        return $this->factors[$key] ??= $this->catalogHelper->getTaxPrice(
            $product,
            self::SAMPLE_PRICE,
            $this->taxConfig->getPriceDisplayType($store) !== TaxConfig::DISPLAY_TYPE_EXCLUDING_TAX,
            null,
            null,
            null,
            $store,
            null,
            false
        ) / self::SAMPLE_PRICE;
    }
}
