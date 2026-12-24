<?php
declare(strict_types=1);

namespace Ordo\Automation\Model;

use Magento\Authorization\Model\UserContextInterface;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use Ordo\Automation\Api\Data\FreeGiftEligibilityInterface;
use Ordo\Automation\Api\Data\FreeGiftSelectionInterface;
use Ordo\Automation\Api\FreeGiftManagementInterface;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\ResourceModel\FreeGiftOffer\CollectionFactory as FreeGiftOfferCollectionFactory;
use Ordo\Automation\Model\ResourceModel\FreeGiftOfferProduct\CollectionFactory as FreeGiftOfferProductCollectionFactory;
use Ordo\Automation\Model\ResourceModel\FreeGiftOfferTier\CollectionFactory as FreeGiftOfferTierCollectionFactory;
use Ordo\Automation\Model\ResourceModel\QuoteGiftItem as QuoteGiftItemResource;
use Ordo\Automation\Model\ResourceModel\QuoteGiftItem\CollectionFactory as QuoteGiftItemCollectionFactory;

class FreeGiftManagement implements FreeGiftManagementInterface
{
    /**
     * Quote item option that makes a gift its own cart line: Magento joins a product with an
     * existing line only when their options are equal.
     */
    public const string GIFT_LINE_OPTION = 'ordo_free_gift';

    public function __construct(
        private readonly CartRepositoryInterface $cartRepository,
        private readonly FreeGiftOfferCollectionFactory $offerCollectionFactory,
        private readonly FreeGiftOfferTierCollectionFactory $tierCollectionFactory,
        private readonly FreeGiftOfferProductCollectionFactory $productCollectionFactory,
        private readonly QuoteGiftItemCollectionFactory $giftItemCollectionFactory,
        private readonly QuoteGiftItemFactory $giftItemFactory,
        private readonly QuoteGiftItemResource $giftItemResource,
        private readonly FreeGiftEligibilityFactory $eligibilityFactory,
        private readonly ProductRepositoryInterface $productRepository,
        private readonly UserContextInterface $userContext,
        private readonly Config $config
    ) {
    }

    public function getEligibility(int $cartId): FreeGiftEligibilityInterface
    {
        $quote = $this->cartRepository->get($cartId);
        $this->assertOwnership($quote);
        return $this->computeEligibility($quote);
    }

    public function selectGifts(int $cartId, FreeGiftSelectionInterface $selection): FreeGiftEligibilityInterface
    {
        $skus = array_values($selection->getSkus());
        if (count($skus) !== count(array_unique($skus))) {
            throw new InputException(__('The gift selection contains duplicate SKUs.'));
        }

        $quote = $this->cartRepository->get($cartId);
        $this->assertOwnership($quote);
        $eligibility = $this->computeEligibility($quote);

        if (count($skus) > $eligibility->getEarnedSlots()) {
            throw new LocalizedException(
                __('You may select at most %1 gift(s) with the current cart subtotal.', $eligibility->getEarnedSlots())
            );
        }

        $skuToOfferId = $this->mapEligibleSkusToOfferId($this->activeOfferIds($quote));
        foreach ($skus as $sku) {
            if (!isset($skuToOfferId[$sku])) {
                throw new InputException(__('SKU "%1" is not an eligible free gift for this cart.', $sku));
            }
        }

        $replacedMarkers = $this->removeExistingGiftItems($quote);

        $addedItems = [];
        foreach ($skus as $sku) {
            $addedItems[$sku] = $this->addGiftItem($quote, $sku);
        }

        $quote->collectTotals();
        $this->cartRepository->save($quote);

        // Only now: when a new gift can't be added, the old one stays in the cart and must stay
        // counted, or it would be a free product on top of the slots the cart has earned.
        foreach ($replacedMarkers as $marker) {
            $this->giftItemResource->delete($marker);
        }

        // Quote items only get a real item_id once the quote itself has been persisted — the
        // objects added above are the same in-memory instances Magento's save path populates,
        // so their id is only trustworthy to read *after* save(), not right after addProduct().
        foreach ($addedItems as $sku => $item) {
            $giftItem = $this->giftItemFactory->create();
            $giftItem->setQuoteId((int) $quote->getId());
            $giftItem->setQuoteItemId((int) $item->getId());
            $giftItem->setOfferId($skuToOfferId[$sku]);
            $giftItem->setSku($sku);
            $this->giftItemResource->save($giftItem);
        }

        return $this->computeEligibility($quote);
    }

    /**
     * A logged-in customer may only act on their own cart - a genuinely anonymous caller
     * ($customerId null) is still waved through unconditionally, same as before: this is also
     * the real headless/guest-checkout path (see Test\Integration\FreeGiftManagementScenarioTest),
     * and the raw integer cartId being guessable-by-iteration is not a vulnerability for a caller
     * who was never authenticated as anyone to begin with.
     *
     * What changed from the original check: it used to ALSO wave through an *authenticated*
     * caller whenever the quote's own customer_id was 0 - i.e. any logged-in customer could pass
     * an arbitrary cartId belonging to an unrelated, orphaned guest quote and the "ownership"
     * check would simply no-op, because there was nothing on that quote to compare against. That
     * let any real customer account iterate cartIds and tamper with a stranger's guest cart. Now
     * an authenticated caller is held to a strict match against the quote's own customer_id,
     * full stop - same pattern as the already-correct OfferManagement::selfExtend(). Same "not
     * found" response for a wrong owner as for a missing cart - avoids leaking that a cart exists
     * but belongs to someone else.
     */
    private function assertOwnership(Quote $quote): void
    {
        $customerId = $this->userContext->getUserId();
        if ($customerId !== null && (int) $quote->getCustomerId() !== (int) $customerId) {
            throw new NoSuchEntityException(__('Cart with id "%1" does not exist.', $quote->getId()));
        }
    }

    private function addGiftItem(Quote $quote, string $sku): \Magento\Quote\Model\Quote\Item
    {
        // A clone, because the repository hands the same object to anyone else adding this product
        // as a paid one in this request.
        /** @var \Magento\Catalog\Model\Product $product */
        $product = clone $this->productRepository->get($sku);
        $product->addCustomOption(self::GIFT_LINE_OPTION, '1');
        $result = $quote->addProduct($product, 1);

        if (is_string($result)) {
            throw new LocalizedException(__('Could not add gift "%1" to the cart: %2', $sku, $result));
        }

        $result->setCustomPrice(0.0);
        $result->setOriginalCustomPrice(0.0);
        $result->getProduct()->setIsSuperMode(true);

        return $result;
    }

    /**
     * @return QuoteGiftItem[] the marker rows of the removed items, for the caller to delete
     */
    private function removeExistingGiftItems(Quote $quote): array
    {
        /** @var QuoteGiftItem[] $rows */
        $rows = $this->giftItemCollectionFactory->create()->addQuoteFilter((int) $quote->getId())->getItems();
        foreach ($rows as $row) {
            try {
                $quote->removeItem((int) $row->getQuoteItemId());
            } catch (\Exception) {
                // Item already gone from the quote (e.g. removed by the customer directly) —
                // the marker row is still stale and is deleted with the others.
            }
        }

        return $rows;
    }

    /**
     * @return int[]
     */
    private function activeOfferIds(Quote $quote): array
    {
        if (!$this->config->isFreeGiftEnabled((int) $quote->getStoreId())) {
            return [];
        }

        // Tier min_subtotal is a plain numeric field with no currency selector - implicitly
        // base currency - so it must be compared against the quote's base-currency subtotal,
        // not the display-currency one, or exchange-rate movement on a multi-currency store can
        // push a cart across the threshold in the wrong direction.
        $subtotal = (float) $quote->getBaseSubtotal();
        $offers = $this->offerCollectionFactory->create()->addEnabledFilter();
        $offerIds = array_map('intval', $offers->getAllIds());
        if ($offerIds === []) {
            return [];
        }

        $tiersByOffer = [];
        foreach ($this->tierCollectionFactory->create()->addOffersFilter($offerIds) as $tier) {
            $tiersByOffer[$tier->getOfferId()][] = $tier;
        }

        $activeOfferIds = [];
        foreach ($tiersByOffer as $offerId => $tiers) {
            if ($this->earnedSlotsForOffer($tiers, $subtotal) > 0) {
                $activeOfferIds[] = (int) $offerId;
            }
        }

        return $activeOfferIds;
    }

    /**
     * @param \Ordo\Automation\Model\FreeGiftOfferTier[] $tiers
     */
    private function earnedSlotsForOffer(array $tiers, float $subtotal): int
    {
        $earned = 0;
        foreach ($tiers as $tier) {
            if ($tier->getMinSubtotal() <= $subtotal) {
                $earned += $tier->getGiftSlots();
            }
        }
        return $earned;
    }

    /**
     * @param int[] $activeOfferIds
     * @return array<string, int> sku => offer_id, first offer whose pool contains the sku wins
     */
    private function mapEligibleSkusToOfferId(array $activeOfferIds): array
    {
        if ($activeOfferIds === []) {
            return [];
        }

        $map = [];
        foreach ($this->productCollectionFactory->create()->addOffersFilter($activeOfferIds) as $product) {
            $sku = $product->getSku();
            $map[$sku] ??= $product->getOfferId();
        }

        return $map;
    }

    private function computeEligibility(Quote $quote): FreeGiftEligibilityInterface
    {
        $quote->collectTotals();

        $activeOfferIds = $this->activeOfferIds($quote);
        $earned = 0;
        if ($activeOfferIds !== []) {
            $subtotal = (float) $quote->getBaseSubtotal();
            /** @var \Ordo\Automation\Model\FreeGiftOfferTier[] $tiers */
            $tiers = iterator_to_array($this->tierCollectionFactory->create()->addOffersFilter($activeOfferIds));
            $earned = $this->earnedSlotsForOffer($tiers, $subtotal);
        }

        $eligibleSkus = array_keys($this->mapEligibleSkusToOfferId($activeOfferIds));
        // A gift no longer earned was dropped while the totals were collected (Observer\
        // TrimExcessFreeGifts), but its marker row stays until the cart is saved.
        $used = min(
            $earned,
            $this->giftItemCollectionFactory->create()->addQuoteFilter((int) $quote->getId())->getSize()
        );
        $remaining = $earned - $used;

        return $this->eligibilityFactory->create()
            ->setEarnedSlots($earned)
            ->setUsedSlots($used)
            ->setRemainingSlots($remaining)
            ->setEligibleSkus($eligibleSkus);
    }
}
