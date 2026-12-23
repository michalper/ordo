<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Recommendation;

use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\Framework\App\ResourceConnection;

/**
 * Orders keep the SKU of the variant that was bought (a red shirt in M). A variant usually has no page
 * of its own, so a link to it ends with "not found": the page to show is the one of its parent.
 */
class ProductPageResolver
{
    public function __construct(
        private readonly CollectionFactory $productCollectionFactory,
        private readonly ResourceConnection $resourceConnection
    ) {
    }

    /**
     * @param string[] $skus
     * @return array<string, list<string>> lowercase SKU => SKUs of the products whose page shows it: the
     *     product itself, or the parents of a variant. A deleted product is left out.
     */
    public function resolve(array $skus): array
    {
        if ($skus === []) {
            return [];
        }

        $collection = $this->productCollectionFactory->create();
        $collection->addAttributeToFilter('sku', ['in' => $skus]);
        $collection->addAttributeToSelect('visibility');

        $pages = [];
        $variants = [];
        /** @var Product $product */
        foreach ($collection as $product) {
            $sku = (string) $product->getSku();
            if ((int) $product->getVisibility() === Visibility::VISIBILITY_NOT_VISIBLE) {
                $variants[(int) $product->getId()] = strtolower($sku);
            } else {
                $pages[strtolower($sku)] = [$sku];
            }
        }

        foreach ($this->parentRows(array_keys($variants)) as $row) {
            $pages[$variants[(int) $row['child_id']]][] = $row['sku'];
        }

        return $pages;
    }

    /**
     * @param int[] $variantIds
     * @return array<array{child_id: string, sku: string}>
     */
    private function parentRows(array $variantIds): array
    {
        if ($variantIds === []) {
            return [];
        }

        $connection = $this->resourceConnection->getConnection();
        $select = $connection->select()
            ->from(['r' => $this->resourceConnection->getTableName('catalog_product_relation')], ['child_id'])
            ->joinInner(
                ['p' => $this->resourceConnection->getTableName('catalog_product_entity')],
                'p.entity_id = r.parent_id',
                ['sku']
            )
            ->where('r.child_id IN (?)', $variantIds)
            ->order(['r.child_id', 'r.parent_id']);

        /** @var array<array{child_id: string, sku: string}> $rows */
        $rows = $connection->fetchAll($select);

        return $rows;
    }
}
