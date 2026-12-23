<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\PriceWatch;

use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\CatalogInventory\Model\ResourceModel\Stock\Status;

/**
 * Which products are in stock. A product from ProductRepositoryInterface::getList() doesn't know:
 * outside the storefront nothing adds the stock status to it, and isSalable() then answers yes for
 * every enabled product.
 */
class SalableProductReader
{
    public function __construct(
        private readonly CollectionFactory $productCollectionFactory,
        private readonly Status $stockStatusResource
    ) {
    }

    /**
     * One query, on the same stock index the category pages use (with several sources too).
     *
     * @param int[] $productIds
     * @return array<int, true> by product ID
     */
    public function read(array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }

        $collection = $this->productCollectionFactory->create();
        $collection->addIdFilter(array_values(array_unique($productIds)));
        $this->stockStatusResource->addStockDataToCollection($collection, true);

        $salable = [];
        /** @var int|string $productId */
        foreach ($collection->getAllIds() as $productId) {
            $salable[(int) $productId] = true;
        }

        return $salable;
    }
}
