<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Recommendation;

use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Attribute\Source\Status as ProductStatus;
use Magento\Catalog\Model\ResourceModel\Product\Collection;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\CatalogInventory\Model\ResourceModel\Stock\Status as StockStatus;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Products a customer can buy in the current store: enabled, in this website and in stock. Order
 * history and best-seller lists know none of that, so whatever comes from them goes through here
 * before it is shown to anybody.
 */
class SellableProductFilter
{
    public function __construct(
        private readonly CollectionFactory $productCollectionFactory,
        private readonly StockStatus $stockStatusResource,
        private readonly StoreManagerInterface $storeManager
    ) {
    }

    public function apply(Collection $collection): void
    {
        $collection->addStoreFilter((int) $this->storeManager->getStore()->getId());
        $collection->addAttributeToFilter('status', ['eq' => ProductStatus::STATUS_ENABLED]);
        // The flag stops Magento from joining the same table again when a storefront collection loads.
        // Its own helper sets it too, but lets sold out products through if the shop displays them.
        $this->stockStatusResource->addStockDataToCollection($collection, true);
        $collection->setFlag('has_stock_status_filter', true);
    }

    /**
     * @param string[] $skus
     * @return list<string> the sellable ones, in the given order
     */
    public function filter(array $skus): array
    {
        if ($skus === []) {
            return [];
        }

        $collection = $this->productCollectionFactory->create();
        $collection->addAttributeToFilter('sku', ['in' => $skus]);
        $this->apply($collection);

        $sellable = [];
        /** @var Product $product */
        foreach ($collection as $product) {
            $sellable[strtolower((string) $product->getSku())] = true;
        }

        return array_values(array_filter(
            $skus,
            static fn (string $sku): bool => isset($sellable[strtolower($sku)])
        ));
    }
}
