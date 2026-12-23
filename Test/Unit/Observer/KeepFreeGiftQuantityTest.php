<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Observer;

use Magento\Framework\Event;
use Magento\Framework\Event\Observer as EventObserver;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Item;
use Magento\Quote\Model\Quote\Item\Option;
use Ordo\Automation\Model\QuoteGiftItem;
use Ordo\Automation\Model\ResourceModel\QuoteGiftItem\Collection as GiftItemCollection;
use Ordo\Automation\Model\ResourceModel\QuoteGiftItem\CollectionFactory as GiftItemCollectionFactory;
use Ordo\Automation\Observer\KeepFreeGiftQuantity;
use Ordo\Automation\Test\Unit\QuoteItemTestDouble;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class KeepFreeGiftQuantityTest extends TestCase
{
    private GiftItemCollectionFactory&MockObject $giftItemCollectionFactory;

    protected function setUp(): void
    {
        $this->giftItemCollectionFactory = $this->createMock(GiftItemCollectionFactory::class);
    }

    private function item(int $id, float|string|null $customPrice, float $qty, bool $isGift, ?int $newQty): Item
    {
        $item = $this->createPartialMock(QuoteItemTestDouble::class, ['getItemId', 'getQty', 'getOptionsByCode', 'setQty']);
        $item->setData('custom_price', $customPrice);
        $item->method('getItemId')->willReturn($id);
        $item->method('getQty')->willReturn($qty);
        $item->method('getOptionsByCode')->willReturn($isGift ? ['ordo_free_gift' => $this->createStub(Option::class)] : []);
        if ($newQty === null) {
            $item->expects(self::never())->method('setQty');
        } else {
            $item->expects(self::once())->method('setQty')->with($newQty);
        }

        return $item;
    }

    /**
     * @param Item[] $items
     */
    private function collectTotals(array $items): void
    {
        $quote = $this->createStub(Quote::class);
        $quote->method('getId')->willReturn(42);
        $quote->method('getAllVisibleItems')->willReturn($items);
        $observer = new EventObserver();
        $observer->setEvent(new Event(['quote' => $quote]));

        (new KeepFreeGiftQuantity($this->giftItemCollectionFactory))->execute($observer);
    }

    public function testAGiftLineGoesBackToOneUnitAndOtherLinesAreLeftAlone(): void
    {
        $this->giftItemCollectionFactory->expects(self::never())->method('create');

        $this->collectTotals([
            $this->item(1, null, 5.0, false, null),
            $this->item(2, 12.5, 5.0, false, null),
            $this->item(3, '0.0000', 1.0, true, null),
            $this->item(4, '0.0000', 10.0, true, 1),
        ]);
    }

    /**
     * A cart from before the upgrade has only the marker row. A free line of somebody else (a
     * custom price of 0 set in the admin) is not a gift.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testAGiftKnownOnlyByItsMarkerRowGoesBackToOneUnit(): void
    {
        $collection = $this->createMock(GiftItemCollection::class);
        $collection->expects(self::once())->method('addQuoteFilter')->with(42)->willReturnSelf();
        $collection->method('getItemByColumnValue')->willReturnMap([
            ['quote_item_id', '7', null],
            ['quote_item_id', '8', $this->createStub(QuoteGiftItem::class)],
        ]);
        $this->giftItemCollectionFactory->expects(self::once())->method('create')->willReturn($collection);

        $this->collectTotals([
            $this->item(7, 0.0, 3.0, false, null),
            $this->item(8, 0.0, 10.0, false, 1),
        ]);
    }
}
