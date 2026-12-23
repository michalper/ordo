<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\ContentBlock;

use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory as ProductCollectionFactory;
use Magento\Framework\App\CacheInterface;
use Magento\Framework\Serialize\SerializerInterface;
use Magento\SalesRule\Model\RuleFactory;
use Magento\Store\Model\StoreManagerInterface;
use Ordo\Automation\Model\Recommendation\SellableProductFilter;

/**
 * SKUs of catalog products matching a cart price rule's "Apply the rule to cart items matching
 * these conditions" (the rule's "Actions" tab, confirmed against
 * Magento\SalesRule\Model\Validator — canApplyDiscount()/collectDiscountAmounts() both call
 * $rule->getActions()->validate($item), never $rule->getConditions() for per-item filtering;
 * getConditions() is the order-level condition set (subtotal, coupon, etc.), while getActions()
 * is hydrated from actions_serialized as a Rule\Condition\Product\Combine — see
 * Model\Rule::getActionsInstance()) — the "source": "rule" branch of a product_feed content
 * block.
 *
 * There is no bulk "evaluate this combine against N products at once" API on
 * Rule\Condition\Product\Combine — it validates one product/item at a time
 * (Rule\Condition\Product::validate(\Magento\Framework\Model\AbstractModel $model), which reads
 * $model->getProduct() first before falling back to a repository lookup by $model->getProductId()
 * — see that class's docblock). Passing a Product instance directly as $model with its own
 * "product" data key set to itself satisfies that check without needing a fake quote item.
 *
 * Scans the catalog page by page (self::PAGE_SIZE at a time), stopping once $limit matches are
 * found or self::MAX_SCANNED products have been examined — same bounded-scan discipline as
 * RfmCalculator/ProductRecommender elsewhere in this module, since a rule with a broad/no
 * condition could otherwise force a full-catalog scan on every content block resolve. The database
 * first narrows the catalog to products that can match (RuleCandidateFilter), so the bound applies
 * to those: a rule about one SKU or category finds its products wherever they are in the catalog.
 *
 * The result is the same for every customer, so it is cached for CACHE_LIFETIME seconds: a
 * campaign email renders the block once per recipient, and each scan loads up to 2000 products.
 * An edited rule or product shows up after at most that long; "no matches" is cached as well.
 */
class RuleProductLister
{
    private const int PAGE_SIZE = 200;

    private const int MAX_SCANNED = 2000;

    public const int CACHE_LIFETIME = 600;

    private const string CACHE_KEY_PREFIX = 'ordo_rule_product_skus_';

    public function __construct(
        private readonly RuleFactory $ruleFactory,
        private readonly ProductCollectionFactory $productCollectionFactory,
        private readonly CacheInterface $cache,
        private readonly SerializerInterface $serializer,
        private readonly StoreManagerInterface $storeManager,
        private readonly RuleCandidateFilter $candidateFilter,
        private readonly SellableProductFilter $sellableProductFilter
    ) {
    }

    /**
     * @return string[]
     */
    public function getSkus(int $ruleId, int $limit): array
    {
        if ($ruleId <= 0 || $limit <= 0) {
            return [];
        }

        // Per store view: attribute values, and so the matches, can differ between them.
        $cacheKey = self::CACHE_KEY_PREFIX . implode('_', [$this->storeManager->getStore()->getId(), $ruleId, $limit]);
        $cached = $this->cache->load($cacheKey);
        if ($cached) {
            return array_values(array_filter((array) $this->serializer->unserialize($cached), is_string(...)));
        }

        $skus = $this->findSkus($ruleId, $limit);
        $this->cache->save((string) $this->serializer->serialize($skus), $cacheKey, [], self::CACHE_LIFETIME);

        return $skus;
    }

    /**
     * @return string[]
     */
    private function findSkus(int $ruleId, int $limit): array
    {
        $rule = $this->ruleFactory->create();
        $rule->load($ruleId);
        if (!$rule->getRuleId()) {
            return [];
        }

        $combine = $rule->getActions();

        $skus = [];
        $scanned = 0;
        $page = 1;

        while (count($skus) < $limit && $scanned < self::MAX_SCANNED) {
            $collection = $this->productCollectionFactory->create();
            $collection->addAttributeToSelect('*');
            $this->candidateFilter->apply($collection, $combine);
            $this->sellableProductFilter->apply($collection);
            // Newest first, because the block is called "New Arrivals". Some order is needed anyway:
            // without one the database may repeat or skip products between pages.
            $collection->addAttributeToSort('entity_id', 'DESC');
            $collection->setPageSize(self::PAGE_SIZE);
            $collection->setCurPage($page);

            $items = $collection->getItems();
            if ($items === []) {
                break;
            }

            foreach ($items as $product) {
                if (count($skus) >= $limit) {
                    break;
                }

                $scanned++;

                // Rule\Condition\Product::validate() calls $model->getProduct() before falling
                // back to a repository lookup — pointing that back at the product itself avoids
                // both a redundant lookup and needing a fake quote item.
                $product->setData('product', $product);

                if ($combine->validate($product)) {
                    $skus[] = (string) $product->getSku();
                }

                if ($scanned >= self::MAX_SCANNED) {
                    break;
                }
            }

            if (count($items) < self::PAGE_SIZE) {
                break;
            }

            $page++;
        }

        return $skus;
    }
}
