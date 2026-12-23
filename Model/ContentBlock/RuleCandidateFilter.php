<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\ContentBlock;

use Magento\Catalog\Model\ResourceModel\Product\Collection as ProductCollection;
use Magento\Rule\Model\Condition\Combine;
use Magento\SalesRule\Model\Rule\Condition\Product as ProductCondition;
use Magento\SalesRule\Model\Rule\Condition\Product\Combine as ProductCombine;
use Magento\SalesRule\Model\Rule\Condition\Product\Found;
use Magento\SalesRule\Model\Rule\Condition\Product\Subselect;

/**
 * Narrows a product collection to the products that can match a cart price rule's product
 * conditions, so RuleProductLister examines those instead of the first products of the catalog.
 *
 * It only ever drops products that certainly don't match: a condition it can't express exactly
 * enough in SQL (a price, "is not", a multiselect, "ANY of these") is skipped, and the caller still
 * asks the rule itself about every product left. See docs/adr/0143.
 */
class RuleCandidateFilter
{
    private const array EXACT_OPERATORS = ['==', '()'];

    private const array EXACT_INPUTS = ['select', 'boolean', 'text'];

    private const array EXACT_BACKENDS = ['static', 'varchar', 'int'];

    /**
     * @param object $combine the rule's getActions(): Magento documents a different class than the
     *     Combine it returns
     */
    public function apply(ProductCollection $collection, object $combine): void
    {
        if (!$combine instanceof Combine) {
            return;
        }

        /** @var array<int, mixed> $conditions */
        $conditions = (array) $combine->getConditions();
        // "ALL of these are TRUE" - with a single condition, ANY means the same.
        if (!$combine->getData('value') || ($combine->getData('aggregator') !== 'all' && count($conditions) !== 1)) {
            return;
        }

        foreach ($conditions as $condition) {
            if ($condition instanceof ProductCondition) {
                $this->applyCondition($collection, $condition);
            } elseif ($condition instanceof ProductCombine
                && !$condition instanceof Found
                && !$condition instanceof Subselect
            ) {
                $this->apply($collection, $condition);
            }
        }
    }

    private function applyCondition(ProductCollection $collection, ProductCondition $condition): void
    {
        // Set for "the parent item only" / "the child item only" - about cart items, not products.
        if ($condition->getData('attribute_scope')) {
            return;
        }

        $values = array_filter((array) $condition->getValueParsed(), is_scalar(...));
        // An empty value or 0 also matches products that have no value stored at all.
        if ($values === [] || array_filter($values) !== $values) {
            return;
        }

        $attribute = $condition->getData('attribute');
        $operator = $condition->getData('operator');
        if (!is_string($attribute)) {
            return;
        }

        if ($attribute === 'category_ids') {
            if (in_array($operator, ['==', '{}', '()'], true)) {
                $this->applyCategories($collection, array_map(static fn (mixed $id): int => (int) $id, $values));
            }

            return;
        }

        if (in_array($operator, self::EXACT_OPERATORS, true) && $this->isExact($condition, $attribute)) {
            $collection->addAttributeToFilter($attribute, ['in' => $values]);
        }
    }

    private function isExact(ProductCondition $condition, string $attribute): bool
    {
        if ($attribute === 'sku' || $attribute === 'attribute_set_id') {
            return true;
        }

        $eavAttribute = $condition->getAttributeObject();

        return $eavAttribute->getId()
            && in_array($eavAttribute->getFrontendInput(), self::EXACT_INPUTS, true)
            && in_array($eavAttribute->getBackendType(), self::EXACT_BACKENDS, true);
    }

    /**
     * Includes every subcategory: the rule counts a product as being in a parent ("anchor")
     * category too.
     *
     * @param int[] $categoryIds
     */
    private function applyCategories(ProductCollection $collection, array $categoryIds): void
    {
        $products = $collection->getConnection()->select()
            ->from(['target' => $collection->getTable('catalog_category_entity')], [])
            ->joinInner(
                ['descendant' => $collection->getTable('catalog_category_entity')],
                "descendant.entity_id = target.entity_id OR descendant.path LIKE CONCAT(target.path, '/%')",
                []
            )
            ->joinInner(
                ['link' => $collection->getTable('catalog_category_product')],
                'link.category_id = descendant.entity_id',
                ['product_id']
            )
            ->where('target.entity_id IN (?)', $categoryIds);

        $collection->addAttributeToFilter('entity_id', ['in' => $products]);
    }
}
