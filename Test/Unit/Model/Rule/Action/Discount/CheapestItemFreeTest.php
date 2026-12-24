<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\Rule\Action\Discount;

use Magento\Quote\Model\Quote\Item\AbstractItem;
use Magento\SalesRule\Model\Rule;
use Magento\SalesRule\Model\Rule\Action\Discount\Data as DiscountData;
use Magento\SalesRule\Model\Rule\Action\Discount\DataFactory as DiscountDataFactory;
use Ordo\Automation\Model\Rule\Action\Discount\CheapestItemFree;
use Ordo\Automation\Model\Rule\Action\Discount\QualifyingSetTracker;
use PHPUnit\Framework\TestCase;

class CheapestItemFreeTest extends TestCase
{
    public function testFixQuantityReturnsQtyUnchanged(): void
    {
        $tracker = $this->createStub(QualifyingSetTracker::class);
        $discountDataFactory = $this->createStub(DiscountDataFactory::class);

        $action = new CheapestItemFree($tracker, $discountDataFactory);

        self::assertSame(3.0, $action->fixQuantity(3.0, $this->createStub(Rule::class)));
    }

    public function testCalculateReturnsZeroDiscountWhenNotFreeItem(): void
    {
        $tracker = $this->createStub(QualifyingSetTracker::class);
        $tracker->method('isFreeItem')->willReturn(false);

        $discountData = $this->createMock(DiscountData::class);
        $discountData->expects(self::never())->method('setAmount');

        $discountDataFactory = $this->createStub(DiscountDataFactory::class);
        $discountDataFactory->method('create')->willReturn($discountData);

        $action = new CheapestItemFree($tracker, $discountDataFactory);
        $rule = $this->createStub(Rule::class);
        $item = $this->createStub(AbstractItem::class);

        self::assertSame($discountData, $action->calculate($rule, $item, 2));
    }

    public function testCalculateDiscountsOneUnitWhenFreeItem(): void
    {
        $tracker = $this->createStub(QualifyingSetTracker::class);
        $tracker->method('isFreeItem')->willReturn(true);

        $discountData = $this->createMock(DiscountData::class);
        $discountData->expects(self::once())->method('setAmount')->with(10.0);
        $discountData->expects(self::once())->method('setBaseAmount')->with(10.0);
        $discountData->expects(self::once())->method('setOriginalAmount')->with(10.0);
        $discountData->expects(self::once())->method('setBaseOriginalAmount')->with(10.0);

        $discountDataFactory = $this->createStub(DiscountDataFactory::class);
        $discountDataFactory->method('create')->willReturn($discountData);

        $action = new CheapestItemFree($tracker, $discountDataFactory);
        $rule = $this->createStub(Rule::class);

        $item = $this->createStub(AbstractItem::class);
        $item->method('getCalculationPrice')->willReturn(10.0);
        $item->method('getBaseCalculationPrice')->willReturn(10.0);

        self::assertSame($discountData, $action->calculate($rule, $item, 3));
    }

    /**
     * With discounts applied to prices including tax, Magento sets a separate price to discount.
     */
    public function testCalculateDiscountsThePriceMagentoSetForDiscounts(): void
    {
        $tracker = $this->createStub(QualifyingSetTracker::class);
        $tracker->method('isFreeItem')->willReturn(true);

        $discountData = $this->createMock(DiscountData::class);
        $discountData->expects(self::once())->method('setAmount')->with(123.0);
        $discountData->expects(self::once())->method('setBaseAmount')->with(246.0);

        $discountDataFactory = $this->createStub(DiscountDataFactory::class);
        $discountDataFactory->method('create')->willReturn($discountData);

        $item = $this->createStub(AbstractItem::class);
        $item->method('getCalculationPrice')->willReturn(100.0);
        $item->method('getBaseCalculationPrice')->willReturn(200.0);
        $item->method('__call')->willReturnMap([
            ['getDiscountCalculationPrice', [], 123.0],
            ['getBaseDiscountCalculationPrice', [], 246.0],
        ]);

        (new CheapestItemFree($tracker, $discountDataFactory))->calculate($this->createStub(Rule::class), $item, 3);
    }

    /**
     * A product sold by weight: less than one unit in the cart is discounted for what is there.
     */
    public function testHalfAUnitAtTheOrdinaryPriceWhenADiscountPriceIsMissing(): void
    {
        $tracker = $this->createStub(QualifyingSetTracker::class);
        $tracker->method('isFreeItem')->willReturn(true);

        $discountData = $this->createMock(DiscountData::class);
        $discountData->expects(self::once())->method('setAmount')->with(50.0);
        $discountData->expects(self::once())->method('setBaseAmount')->with(100.0);

        $discountDataFactory = $this->createStub(DiscountDataFactory::class);
        $discountDataFactory->method('create')->willReturn($discountData);

        $item = $this->createStub(AbstractItem::class);
        $item->method('getCalculationPrice')->willReturn(100.0);
        $item->method('getBaseCalculationPrice')->willReturn(200.0);
        $item->method('__call')->willReturnMap([
            ['getDiscountCalculationPrice', [], 123.0],
            ['getBaseDiscountCalculationPrice', [], null],
        ]);

        (new CheapestItemFree($tracker, $discountDataFactory))->calculate($this->createStub(Rule::class), $item, 0.5);
    }
}
