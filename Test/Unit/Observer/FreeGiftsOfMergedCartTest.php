<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Observer;

use Magento\Framework\Event;
use Magento\Framework\Event\Observer as EventObserver;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Item;
use Ordo\Automation\Model\QuoteGiftItem;
use Ordo\Automation\Model\QuoteGiftItemFactory;
use Ordo\Automation\Model\ResourceModel\QuoteGiftItem as QuoteGiftItemResource;
use Ordo\Automation\Model\ResourceModel\QuoteGiftItem\Collection as GiftItemCollection;
use Ordo\Automation\Model\ResourceModel\QuoteGiftItem\CollectionFactory as GiftItemCollectionFactory;
use Ordo\Automation\Observer\RememberFreeGiftsOfMergedCart;
use Ordo\Automation\Observer\SaveFreeGiftMarkerOfMergedCart;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class FreeGiftsOfMergedCartTest extends TestCase
{
    public function testTheOfferIsNotedOnTheGiftLinesOfTheCartBeingCopied(): void
    {
        $gift = $this->item(['item_id' => 7]);
        $source = $this->createStub(Quote::class);
        $source->method('getId')->willReturn('42');
        $source->method('getItemById')->willReturnMap([[6, false], [7, $gift]]);

        $collection = $this->createMock(GiftItemCollection::class);
        $collection->expects(self::once())->method('addQuoteFilter')->with(42)->willReturnSelf();
        // The first gift was already taken out of the cart, the second is still there.
        $collection->expects(self::once())->method('getIterator')
            ->willReturn(new \ArrayIterator([$this->marker(6, 3), $this->marker(7, 4)]));

        (new RememberFreeGiftsOfMergedCart($this->collectionFactory($collection)))
            ->execute($this->event(['source' => $source]));

        self::assertSame(4, $gift->getData(RememberFreeGiftsOfMergedCart::OFFER_ID));
    }

    public function testACartNeverSavedHasNoGifts(): void
    {
        $factory = $this->createMock(GiftItemCollectionFactory::class);
        $factory->expects(self::never())->method('create');
        $source = $this->createStub(Quote::class);
        $source->method('getId')->willReturn(null);

        (new RememberFreeGiftsOfMergedCart($factory))->execute($this->event(['source' => $source]));
    }

    public function testACopiedGiftGetsItsOwnMarkerOnce(): void
    {
        $item = $this->item(['item_id' => '9', 'quote_id' => '50', 'sku' => 'GIFT', 'ordo_merged_gift_offer_id' => 4]);
        $marker = $this->giftMarker([]);
        $resource = $this->createMock(QuoteGiftItemResource::class);
        $resource->expects(self::once())->method('save')->with($marker);
        $observer = $this->saveObserver($marker, $resource, null);

        $observer->execute($this->event(['item' => $item]));
        $observer->execute($this->event(['item' => $item]));

        self::assertSame(
            ['quote_id' => 50, 'quote_item_id' => 9, 'offer_id' => 4, 'sku' => 'GIFT'],
            $marker->getData()
        );
    }

    public function testALineThatHasItsMarkerGetsNoSecondOne(): void
    {
        $item = $this->item(['item_id' => '9', 'quote_id' => '50', 'sku' => 'GIFT', 'ordo_merged_gift_offer_id' => 4]);
        $resource = $this->createMock(QuoteGiftItemResource::class);
        $resource->expects(self::never())->method('save');

        $this->saveObserver($this->giftMarker([]), $resource, $this->marker(9, 4))
            ->execute($this->event(['item' => $item]));
    }

    /**
     * @param array<string, int|string> $data
     */
    #[DataProvider('ordinaryLines')]
    public function testOtherLinesAreLeftAloneWithoutAQuery(array $data): void
    {
        $factory = $this->createMock(GiftItemCollectionFactory::class);
        $factory->expects(self::never())->method('create');
        $resource = $this->createMock(QuoteGiftItemResource::class);
        $resource->expects(self::never())->method('save');

        (new SaveFreeGiftMarkerOfMergedCart($this->createStub(QuoteGiftItemFactory::class), $resource, $factory))
            ->execute($this->event(['item' => $this->item($data)]));
    }

    /**
     * @return array<string, array{array<string, int|string>}>
     */
    public static function ordinaryLines(): array
    {
        return [
            'not a gift' => [['item_id' => 9, 'quote_id' => 50]],
            'no line ID' => [['quote_id' => 50, 'ordo_merged_gift_offer_id' => 4]],
            'no cart ID' => [['item_id' => 9, 'ordo_merged_gift_offer_id' => 4]],
        ];
    }

    private function saveObserver(
        QuoteGiftItem $newMarker,
        QuoteGiftItemResource $resource,
        ?QuoteGiftItem $existing
    ): SaveFreeGiftMarkerOfMergedCart {
        $collection = $this->createMock(GiftItemCollection::class);
        $collection->expects(self::once())->method('addQuoteFilter')->with(50)->willReturnSelf();
        $collection->expects(self::once())->method('getItemByColumnValue')->with('quote_item_id', '9')
            ->willReturn($existing);
        $markerFactory = $this->createStub(QuoteGiftItemFactory::class);
        $markerFactory->method('create')->willReturn($newMarker);

        return new SaveFreeGiftMarkerOfMergedCart($markerFactory, $resource, $this->collectionFactory($collection));
    }

    /**
     * @param array<string, int|string> $data
     */
    private function item(array $data): Item
    {
        $item = (new \ReflectionClass(Item::class))->newInstanceWithoutConstructor();
        foreach ($data as $key => $value) {
            $item->setData($key, $value);
        }

        return $item;
    }

    private function marker(int $itemId, int $offerId): QuoteGiftItem
    {
        return $this->giftMarker(['quote_item_id' => $itemId, 'offer_id' => $offerId]);
    }

    /**
     * @param array<string, int> $data
     */
    private function giftMarker(array $data): QuoteGiftItem
    {
        $marker = (new \ReflectionClass(QuoteGiftItem::class))->newInstanceWithoutConstructor();
        foreach ($data as $key => $value) {
            $marker->setData($key, $value);
        }

        return $marker;
    }

    private function collectionFactory(GiftItemCollection $collection): GiftItemCollectionFactory
    {
        $factory = $this->createStub(GiftItemCollectionFactory::class);
        $factory->method('create')->willReturn($collection);

        return $factory;
    }

    /**
     * @param array<string, object> $data
     */
    private function event(array $data): EventObserver
    {
        $observer = new EventObserver();
        $observer->setEvent(new Event($data));

        return $observer;
    }
}
