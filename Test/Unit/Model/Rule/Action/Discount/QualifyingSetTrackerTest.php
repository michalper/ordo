<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\Rule\Action\Discount;

use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address\Item as AddressItem;
use Magento\Quote\Model\Quote\Item;
use Magento\SalesRule\Model\Rule;
use Magento\SalesRule\Model\Rule\Condition\Combine;
use Ordo\Automation\Model\Rule\Action\Discount\QualifyingSetTracker;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;

class QualifyingSetTrackerTest extends TestCase
{
    private QualifyingSetTracker $tracker;

    protected function setUp(): void
    {
        $this->tracker = new QualifyingSetTracker();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCheapestQualifyingItemIsChosenAsFree(): void
    {
        $expensive = $this->item(sku: 'expensive-sku', price: 100.0);
        $cheap = $this->item(sku: 'cheap-sku', price: 20.0);
        $quote = $this->quoteWithItems(5, [$expensive, $cheap]);
        $this->assignQuote($expensive, $quote);
        $this->assignQuote($cheap, $quote);

        $rule = $this->ruleThatQualifiesEverything(ruleId: 10);

        self::assertFalse($this->tracker->isFreeItem($rule, $expensive));
        self::assertTrue($this->tracker->isFreeItem($rule, $cheap));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testItemNotMatchingRuleConditionsIsNeverFree(): void
    {
        $onlyItem = $this->item(sku: 'only-sku', price: 20.0);
        $quote = $this->quoteWithItems(5, [$onlyItem]);
        $this->assignQuote($onlyItem, $quote);

        $rule = $this->ruleThatQualifiesNothing(ruleId: 10);

        self::assertFalse($this->tracker->isFreeItem($rule, $onlyItem));
    }

    public function testDecisionIsCachedAcrossCallsForTheSameRuleAndQuote(): void
    {
        $cheap = $this->item(sku: 'cheap-sku', price: 20.0);
        $quote = $this->quoteWithItems(5, [$cheap]);
        $this->assignQuote($cheap, $quote);

        $conditions = $this->createMock(Combine::class);
        // If the tracker re-evaluated conditions on every call instead of caching, this
        // would be called more than twice (once per isFreeItem() call below).
        $conditions->expects(self::exactly(1))->method('validate')->willReturn(true);

        $rule = $this->createStub(Rule::class);
        $rule->method('getId')->willReturn(10);
        $rule->method('getActions')->willReturn($conditions);

        self::assertTrue($this->tracker->isFreeItem($rule, $cheap));
        self::assertTrue($this->tracker->isFreeItem($rule, $cheap));
    }

    public function testOnlyProductsOfTheRuleCount(): void
    {
        $socks = $this->item(sku: 'socks', price: 5.0);
        $shoes = $this->item(sku: 'shoes', price: 50.0);
        $boots = $this->item(sku: 'boots', price: 80.0);
        $this->inOneCart($socks, $shoes, $boots);
        $rule = $this->ruleFor('shoes', 'boots');

        self::assertFalse($this->tracker->isFreeItem($rule, $socks));
        self::assertTrue($this->tracker->isFreeItem($rule, $shoes));
        self::assertFalse($this->tracker->isFreeItem($rule, $boots));
    }

    public function testAConfigurableProductCountsWithThePriceOfItsParentLine(): void
    {
        $shirt = $this->item(sku: 'shirt-red', price: 100.0);
        $variant = $this->item(sku: 'shirt-red', price: 1.0, parent: $shirt);
        $cap = $this->item(sku: 'cap', price: 10.0);
        $this->inOneCart($shirt, $variant, $cap);
        $rule = $this->ruleFor('shirt-red', 'cap');

        self::assertFalse($this->tracker->isFreeItem($rule, $shirt));
        self::assertTrue($this->tracker->isFreeItem($rule, $cap));
    }

    public function testALineMatchesThroughItsVariant(): void
    {
        $variant = $this->item(sku: 'red', price: 0.0);
        $shirt = $this->item(sku: 'shirt', price: 100.0, children: [$variant]);
        $this->inOneCart($shirt);

        self::assertTrue($this->tracker->isFreeItem($this->ruleFor('red'), $shirt));
    }

    public function testPartsOfABundlePricedSeparatelyCount(): void
    {
        $bundle = $this->item(sku: 'bundle', price: 30.0, childrenCalculated: true);
        $part = $this->item(sku: 'part', price: 10.0, parent: $bundle);
        $this->inOneCart($bundle, $part);

        self::assertTrue($this->tracker->isFreeItem($this->ruleFor('bundle', 'part'), $part));
    }

    public function testAProductThatIsFreeAlreadyIsNotTheCheapest(): void
    {
        $gift = $this->item(sku: 'gift', price: 0.0);
        $cap = $this->item(sku: 'cap', price: 10.0);
        $this->inOneCart($gift, $cap);

        self::assertTrue($this->tracker->isFreeItem($this->ruleFor('gift', 'cap'), $cap));
    }

    public function testOnlyOneOfTwoLinesWithTheSameSkuIsFree(): void
    {
        $first = $this->item(sku: 'mug', price: 10.0);
        $second = $this->item(sku: 'mug', price: 10.0);
        $this->inOneCart($first, $second);
        $rule = $this->ruleFor('mug');

        self::assertTrue($this->tracker->isFreeItem($rule, $first));
        self::assertFalse($this->tracker->isFreeItem($rule, $second));
    }

    public function testACopyOfTheLineForOneOfSeveralAddresses(): void
    {
        $first = $this->item(sku: 'mug', price: 10.0);
        $second = $this->item(sku: 'mug', price: 10.0);
        $quote = $this->quoteWithItems(5, [$first, $second]);
        $rule = $this->ruleFor('mug');

        foreach ([[$first, true], [$second, false]] as [$line, $isFree]) {
            $copy = $this->createStub(AddressItem::class);
            $copy->method('getQuote')->willReturn($quote);
            $copy->method('__call')->willReturnMap([['getQuoteItem', [], $line]]);

            self::assertSame($isFree, $this->tracker->isFreeItem($rule, $copy));
        }
    }

    public function testAChangedCartIsDecidedAgain(): void
    {
        $rule = $this->ruleFor('shoes', 'cap');
        $shoes = $this->item(sku: 'shoes', price: 50.0);
        $this->inOneCart($shoes);
        self::assertTrue($this->tracker->isFreeItem($rule, $shoes));

        $shoes = $this->item(sku: 'shoes', price: 50.0);
        $this->inOneCart($shoes, $this->item(sku: 'cap', price: 10.0));
        self::assertFalse($this->tracker->isFreeItem($rule, $shoes));
    }

    private function inOneCart(Item ...$items): void
    {
        $quote = $this->quoteWithItems(5, $items);
        foreach ($items as $item) {
            $this->assignQuote($item, $quote);
        }
    }

    private function ruleFor(string ...$skus): Rule
    {
        $actions = $this->createStub(Combine::class);
        $actions->method('validate')->willReturnCallback(
            static fn (Item $item): bool => in_array($item->getSku(), $skus, true)
        );
        $rule = $this->createStub(Rule::class);
        $rule->method('getId')->willReturn(10);
        $rule->method('getActions')->willReturn($actions);

        return $rule;
    }

    /**
     * Deliberately does NOT mock getItemId(): it is null for a cart that was not saved yet (see
     * VERIFICATION.md #17), which a getItemId()-based mock here would hide.
     */
    private function item(
        string $sku,
        float $price,
        array $children = [],
        ?Item $parent = null,
        bool $childrenCalculated = false
    ): Item {
        $item = $this->createStub(Item::class);
        $item->method('getSku')->willReturn($sku);
        $item->method('getCalculationPrice')->willReturn($price);
        $item->method('getChildren')->willReturn($children);
        $item->method('getParentItem')->willReturn($parent);
        $item->method('isChildrenCalculated')->willReturn($childrenCalculated);

        return $item;
    }

    private function quoteWithItems(int $quoteId, array $items): Quote
    {
        $quote = $this->createStub(Quote::class);
        $quote->method('getId')->willReturn($quoteId);
        $quote->method('getAllItems')->willReturn($items);

        return $quote;
    }

    private function assignQuote(Item $item, Quote $quote): void
    {
        $item->method('getQuote')->willReturn($quote);
    }

    private function ruleThatQualifiesEverything(int $ruleId): Rule
    {
        $conditions = $this->createMock(Combine::class);
        $conditions->method('validate')->willReturn(true);

        $rule = $this->createStub(Rule::class);
        $rule->method('getId')->willReturn($ruleId);
        $rule->method('getActions')->willReturn($conditions);

        return $rule;
    }

    private function ruleThatQualifiesNothing(int $ruleId): Rule
    {
        $conditions = $this->createMock(Combine::class);
        $conditions->method('validate')->willReturn(false);

        $rule = $this->createStub(Rule::class);
        $rule->method('getId')->willReturn($ruleId);
        $rule->method('getActions')->willReturn($conditions);

        return $rule;
    }
}
