<?php
declare(strict_types=1);

namespace Ordo\Automation\Observer;

use Magento\Framework\Event\Observer as EventObserver;
use Magento\Framework\Event\ObserverInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Item;
use Ordo\Automation\Model\FreeGiftManagement;
use Ordo\Automation\Model\ResourceModel\QuoteGiftItem\CollectionFactory as QuoteGiftItemCollectionFactory;

/**
 * One earned gift slot is one free unit, but the customer can change the quantity of any cart line.
 * Runs before the totals are collected, so the cart count, weight and stock check already see 1.
 */
class KeepFreeGiftQuantity implements ObserverInterface
{
    public function __construct(
        private readonly QuoteGiftItemCollectionFactory $giftItemCollectionFactory
    ) {
    }

    public function execute(EventObserver $observer): void
    {
        /** @var Quote $quote */
        $quote = $observer->getEvent()->getData('quote');

        $quoteId = $quote->getId();
        $markerRows = null;
        foreach ($quote->getAllVisibleItems() as $item) {
            /** @var Item $item */
            $customPrice = $item->getData('custom_price');
            if (!is_numeric($customPrice) || (float) $customPrice > 0.0 || $item->getQty() <= 1) {
                continue;
            }

            if (isset($item->getOptionsByCode()[FreeGiftManagement::GIFT_LINE_OPTION])) {
                $item->setQty(1);
                continue;
            }

            // A gift picked before gifts had their own option is only known by its marker row.
            $markerRows ??= $this->giftItemCollectionFactory->create()->addQuoteFilter(
                is_numeric($quoteId) ? (int) $quoteId : 0
            );
            if ($markerRows->getItemByColumnValue('quote_item_id', (string) $item->getItemId()) !== null) {
                $item->setQty(1);
            }
        }
    }
}
