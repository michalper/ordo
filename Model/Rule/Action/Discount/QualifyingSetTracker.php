<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Rule\Action\Discount;

use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Item\AbstractItem;
use Magento\Rule\Model\Condition\Combine;
use Magento\SalesRule\Model\Rule;

/**
 * Magento's SalesRule engine calls DiscountInterface::calculate() once per matching item,
 * one at a time — it never hands a calculator "all the items this rule matched" as a set.
 * "Give the cheapest item in the qualifying set for free" is inherently a cross-item decision,
 * so this tracker recomputes the qualifying set (by re-running the rule's item conditions, the
 * ones on its Actions tab,
 * against every item in the quote) the first time any item for a given rule+quote is asked
 * about in a request, then caches which single item was chosen — so all the individual
 * per-item calculate() calls agree on the same answer within one total-collection pass.
 *
 * The answer is remembered for the cart as it is: totals can be collected several times in one
 * request, with a changed cart in between, so the lines and prices are in the key.
 */
class QualifyingSetTracker
{
    /**
     * @var array<string, string|null> rule, quote and its lines => sku chosen as free, or null if none qualified
     */
    private array $freeSkuByRuleAndQuote = [];

    public function isFreeItem(Rule $rule, AbstractItem $item): bool
    {
        $candidates = $this->discountableItems($item->getQuote());
        $key = json_encode([
            $rule->getId(),
            $item->getQuote()->getId(),
            array_map(
                static fn (AbstractItem $candidate): array => [$candidate->getSku(), $candidate->getCalculationPrice()],
                $candidates
            ),
        ], JSON_THROW_ON_ERROR);

        if (!array_key_exists($key, $this->freeSkuByRuleAndQuote)) {
            $this->freeSkuByRuleAndQuote[$key] = $this->resolveCheapestQualifyingSku($rule, $candidates);
        }

        $resolvedSku = $this->freeSkuByRuleAndQuote[$key];

        return $resolvedSku !== null && $resolvedSku === $item->getSku();
    }

    /**
     * Identifies the chosen item by SKU, not item id. `calculate()` is called with a
     * `Quote\Address\Item` during real discount collection, and `getItemId()` is reliably
     * null there — `Address\Item::importQuoteItem()` copies the source id into
     * `quote_item_id`, not `item_id` — but that turned out unreliable too: at the point
     * this tracker runs, even the underlying `Quote\Item` objects reached via
     * `$item->getQuote()->getAllItems()` have a null item id (this quote hasn't fully
     * round-tripped through the DB in this request yet). SKU is present and stable in both
     * cases, and — since Magento merges a repeat `addProduct()` call for the same SKU into
     * one line item by default — is a reliable stand-in for "this exact line item" for the
     * qualifying-set use case here.
     *
     * @param list<AbstractItem> $candidates
     */
    private function resolveCheapestQualifyingSku(Rule $rule, array $candidates): ?string
    {
        $cheapest = null;

        foreach ($candidates as $candidate) {
            if (!$this->qualifies($rule, $candidate)) {
                continue;
            }

            if ($cheapest === null || $candidate->getCalculationPrice() < $cheapest->getCalculationPrice()) {
                $cheapest = $candidate;
            }
        }

        /** @var string|null $sku */
        $sku = $cheapest?->getSku();

        return $sku;
    }

    /**
     * The lines Magento itself discounts: a configurable product counts as its parent line, the
     * variant under it has no price of its own. A line that is free already, such as a free gift,
     * has nothing to give away.
     *
     * @return list<AbstractItem>
     */
    private function discountableItems(Quote $quote): array
    {
        $items = [];
        /** @var AbstractItem $item */
        foreach ($quote->getAllItems() as $item) {
            /** @var AbstractItem|null $parent */
            $parent = $item->getParentItem();
            if ($item->getCalculationPrice() > 0 && ($parent === null || $parent->isChildrenCalculated())) {
                $items[] = $item;
            }
        }

        return $items;
    }

    /**
     * Same as Magento\SalesRule\Model\RulesApplier: a line also matches through its variant.
     */
    private function qualifies(Rule $rule, AbstractItem $item): bool
    {
        /** @var Combine $actions */
        $actions = $rule->getActions();
        foreach ([$item, ...$item->getChildren()] as $candidate) {
            if ($actions->validate($candidate)) {
                return true;
            }
        }

        return false;
    }
}
