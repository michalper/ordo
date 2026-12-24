<?php
declare(strict_types=1);

namespace Ordo\Automation\Observer;

use Magento\Framework\Event\Observer as EventObserver;
use Magento\Framework\Event\ObserverInterface;
use Magento\Quote\Model\Quote\Item;
use Ordo\Automation\Model\QuoteGiftItemFactory;
use Ordo\Automation\Model\ResourceModel\QuoteGiftItem as QuoteGiftItemResource;
use Ordo\Automation\Model\ResourceModel\QuoteGiftItem\CollectionFactory as QuoteGiftItemCollectionFactory;

/**
 * Second half of RememberFreeGiftsOfMergedCart: the copied gift line has just been saved.
 */
class SaveFreeGiftMarkerOfMergedCart implements ObserverInterface
{
    public function __construct(
        private readonly QuoteGiftItemFactory $giftItemFactory,
        private readonly QuoteGiftItemResource $giftItemResource,
        private readonly QuoteGiftItemCollectionFactory $giftItemCollectionFactory
    ) {
    }

    public function execute(EventObserver $observer): void
    {
        /** @var Item $item */
        $item = $observer->getEvent()->getData('item');
        $offerId = $item->getData(RememberFreeGiftsOfMergedCart::OFFER_ID);
        $itemId = $item->getItemId();
        $quoteId = $item->getQuoteId();
        if (!is_numeric($offerId) || !is_numeric($itemId) || !is_numeric($quoteId)) {
            return;
        }

        $item->unsetData(RememberFreeGiftsOfMergedCart::OFFER_ID);

        // The line of the old cart carries the note too, and has its marker already.
        $markers = $this->giftItemCollectionFactory->create()->addQuoteFilter((int) $quoteId);
        if ($markers->getItemByColumnValue('quote_item_id', (string) $itemId) !== null) {
            return;
        }

        $marker = $this->giftItemFactory->create();
        $marker->setQuoteId((int) $quoteId);
        $marker->setQuoteItemId((int) $itemId);
        $marker->setOfferId((int) $offerId);
        $marker->setSku((string) $item->getSku());
        $this->giftItemResource->save($marker);
    }
}
