<?php
declare(strict_types=1);

namespace Ordo\Automation\Observer;

use Magento\Framework\Event\Observer as EventObserver;
use Magento\Framework\Event\ObserverInterface;
use Magento\Quote\Model\Quote;
use Ordo\Automation\Model\QuoteGiftItem;
use Ordo\Automation\Model\ResourceModel\QuoteGiftItem\CollectionFactory as QuoteGiftItemCollectionFactory;

/**
 * A guest logs in and Magento copies the lines of their cart into the cart of their account. The
 * marker row of a gift stays with the old cart, and a gift without one is an ordinary product for 0
 * that nothing takes out of the cart. This notes the offer on the line before it is copied;
 * SaveFreeGiftMarkerOfMergedCart writes the new marker once the copy has an ID.
 */
class RememberFreeGiftsOfMergedCart implements ObserverInterface
{
    /** On the cart line in memory only, never saved. */
    public const string OFFER_ID = 'ordo_merged_gift_offer_id';

    public function __construct(
        private readonly QuoteGiftItemCollectionFactory $giftItemCollectionFactory
    ) {
    }

    public function execute(EventObserver $observer): void
    {
        /** @var Quote $source */
        $source = $observer->getEvent()->getData('source');
        $sourceId = $source->getId();
        if (!is_numeric($sourceId)) {
            return;
        }

        foreach ($this->giftItemCollectionFactory->create()->addQuoteFilter((int) $sourceId) as $marker) {
            /** @var QuoteGiftItem $marker */
            $itemId = $marker->getQuoteItemId();
            $item = is_numeric($itemId) ? $source->getItemById((int) $itemId) : false;
            if ($item) {
                $item->setData(self::OFFER_ID, $marker->getOfferId());
            }
        }
    }
}
