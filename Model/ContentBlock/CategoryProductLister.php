<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\ContentBlock;

use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory as ProductCollectionFactory;
use Ordo\Automation\Model\Recommendation\SellableProductFilter;

/**
 * SKUs of products that can be bought now and are directly assigned to a category, newest first,
 * bounded by $limit — the "source": "category" branch of a product_feed content block.
 */
class CategoryProductLister
{
    public function __construct(
        private readonly ProductCollectionFactory $productCollectionFactory,
        private readonly SellableProductFilter $sellableProductFilter
    ) {
    }

    /**
     * @return string[]
     */
    public function getSkus(int $categoryId, int $limit): array
    {
        if ($categoryId <= 0 || $limit <= 0) {
            return [];
        }

        $collection = $this->productCollectionFactory->create();
        $collection->addAttributeToSelect('sku');
        $collection->addCategoriesFilter(['eq' => [$categoryId]]);
        $this->sellableProductFilter->apply($collection);
        // The block is called "New Arrivals", and the page size alone would keep the oldest ones.
        $collection->addAttributeToSort('entity_id', 'DESC');
        $collection->setPageSize($limit);

        $skus = [];
        foreach ($collection as $product) {
            $skus[] = (string) $product->getSku();
        }

        return $skus;
    }
}
