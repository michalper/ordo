<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model;

use Magento\Authorization\Model\UserContextInterface;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\FreeGiftEligibility;
use Ordo\Automation\Model\FreeGiftEligibilityFactory;
use Ordo\Automation\Model\FreeGiftManagement;
use Ordo\Automation\Model\FreeGiftOfferProduct;
use Ordo\Automation\Model\FreeGiftOfferTier;
use Ordo\Automation\Model\FreeGiftSelection;
use Ordo\Automation\Model\QuoteGiftItem;
use Ordo\Automation\Model\QuoteGiftItemFactory;
use Ordo\Automation\Model\ResourceModel\FreeGiftOffer\Collection as OfferCollection;
use Ordo\Automation\Model\ResourceModel\FreeGiftOffer\CollectionFactory as OfferCollectionFactory;
use Ordo\Automation\Model\ResourceModel\FreeGiftOfferProduct\Collection as ProductCollection;
use Ordo\Automation\Model\ResourceModel\FreeGiftOfferProduct\CollectionFactory as ProductCollectionFactory;
use Ordo\Automation\Model\ResourceModel\FreeGiftOfferTier\Collection as TierCollection;
use Ordo\Automation\Model\ResourceModel\FreeGiftOfferTier\CollectionFactory as TierCollectionFactory;
use Ordo\Automation\Model\ResourceModel\QuoteGiftItem as QuoteGiftItemResource;
use Ordo\Automation\Model\ResourceModel\QuoteGiftItem\Collection as GiftItemCollection;
use Ordo\Automation\Model\ResourceModel\QuoteGiftItem\CollectionFactory as GiftItemCollectionFactory;
use Ordo\Automation\Test\Unit\CatalogProductTestDouble;
use Ordo\Automation\Test\Unit\QuoteItemTestDouble;
use Ordo\Automation\Test\Unit\QuoteTestDouble;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;

class FreeGiftManagementTest extends AbstractModelTestCase
{
    private CartRepositoryInterface $cartRepository;
    private OfferCollectionFactory $offerCollectionFactory;
    private TierCollectionFactory $tierCollectionFactory;
    private ProductCollectionFactory $productCollectionFactory;
    private GiftItemCollectionFactory $giftItemCollectionFactory;
    private QuoteGiftItemFactory $giftItemFactory;
    private QuoteGiftItemResource $giftItemResource;
    private FreeGiftEligibilityFactory $eligibilityFactory;
    private ProductRepositoryInterface $productRepository;
    private UserContextInterface $userContext;
    private Config $config;
    private FreeGiftManagement $management;

    protected function setUp(): void
    {
        $this->cartRepository = $this->createMock(CartRepositoryInterface::class);
        $this->offerCollectionFactory = $this->createStub(OfferCollectionFactory::class);
        $this->tierCollectionFactory = $this->createStub(TierCollectionFactory::class);
        $this->productCollectionFactory = $this->createStub(ProductCollectionFactory::class);
        $this->giftItemCollectionFactory = $this->createStub(GiftItemCollectionFactory::class);
        $this->giftItemFactory = $this->createStub(QuoteGiftItemFactory::class);
        $this->giftItemResource = $this->createMock(QuoteGiftItemResource::class);
        $this->eligibilityFactory = $this->createStub(FreeGiftEligibilityFactory::class);
        $this->eligibilityFactory->method('create')->willReturnCallback(fn () => new FreeGiftEligibility());
        $this->productRepository = $this->createMock(ProductRepositoryInterface::class);
        $this->userContext = $this->createStub(UserContextInterface::class);
        // Every quote() call below defaults to customer_id 1 - matches here by default so a test
        // that doesn't care about ownership exercises a realistic authenticated-customer-owns-
        // their-own-cart call, not an unauthenticated one (which assertOwnership now always
        // rejects - see FreeGiftManagement::assertOwnership()'s own docblock).
        $this->userContext->method('getUserId')->willReturn(1);
        $this->config = $this->createStub(Config::class);
        $this->config->method('isFreeGiftEnabled')->willReturn(true);

        $this->management = new FreeGiftManagement(
            $this->cartRepository,
            $this->offerCollectionFactory,
            $this->tierCollectionFactory,
            $this->productCollectionFactory,
            $this->giftItemCollectionFactory,
            $this->giftItemFactory,
            $this->giftItemResource,
            $this->eligibilityFactory,
            $this->productRepository,
            $this->userContext,
            $this->config
        );
    }

    /**
     * @param \Ordo\Automation\Model\FreeGiftOfferTier[] $tiers
     */
    private function stubOffersAndTiers(array $offerIds, array $tiers): void
    {
        $offerCollection = $this->createStub(OfferCollection::class);
        $offerCollection->method('addEnabledFilter')->willReturn($offerCollection);
        $offerCollection->method('getAllIds')->willReturn($offerIds);
        $this->offerCollectionFactory->method('create')->willReturn($offerCollection);

        $tierCollection = $this->createStub(TierCollection::class);
        $tierCollection->method('addOffersFilter')->willReturn($tierCollection);
        $tierCollection->method('getIterator')->willReturn(new \ArrayIterator($tiers));
        $this->tierCollectionFactory->method('create')->willReturn($tierCollection);
    }

    /**
     * @param \Ordo\Automation\Model\FreeGiftOfferProduct[] $products
     */
    private function stubProducts(array $products): void
    {
        $productCollection = $this->createStub(ProductCollection::class);
        $productCollection->method('addOffersFilter')->willReturn($productCollection);
        $productCollection->method('getIterator')->willReturn(new \ArrayIterator($products));
        $this->productCollectionFactory->method('create')->willReturn($productCollection);
    }

    /**
     * @param string[] $skus
     */
    private function selection(array $skus): FreeGiftSelection
    {
        return (new FreeGiftSelection())->setSkus($skus);
    }

    private function stubGiftItems(array $rows): void
    {
        $giftCollection = $this->createStub(GiftItemCollection::class);
        $giftCollection->method('addQuoteFilter')->willReturn($giftCollection);
        $giftCollection->method('getSize')->willReturn(count($rows));
        $giftCollection->method('getIterator')->willReturn(new \ArrayIterator($rows));
        $giftCollection->method('getItems')->willReturn($rows);
        $this->giftItemCollectionFactory->method('create')->willReturn($giftCollection);
    }

    private function tier(int $offerId, float $minSubtotal, int $giftSlots): FreeGiftOfferTier
    {
        $tier = new FreeGiftOfferTier($this->makeModelContext(), $this->makeRegistry(), $this->makeModelResource());
        $tier->setOfferId($offerId);
        $tier->setMinSubtotal($minSubtotal);
        $tier->setGiftSlots($giftSlots);
        return $tier;
    }

    private function product(int $offerId, string $sku): FreeGiftOfferProduct
    {
        $product = new FreeGiftOfferProduct($this->makeModelContext(), $this->makeRegistry(), $this->makeModelResource());
        $product->setOfferId($offerId);
        $product->setSku($sku);
        return $product;
    }

    private function quote(
        float $baseSubtotal,
        int $id = 42,
        int $customerId = 1,
        int $storeId = 1,
        ?float $displaySubtotal = null
    ): Quote {
        // getSubtotal()/getBaseSubtotal()/getCustomerId() are magic (__call via AbstractModel),
        // not real declared methods on Quote — PHPUnit 12 removed addMethods(), the only way to
        // stub those, with no replacement (a mock's own generated __call() shadows Quote's, so
        // stubbing getData() doesn't route through it either). QuoteTestDouble gives them a real,
        // declared, therefore-mockable implementation instead.
        $quote = $this->getMockBuilder(QuoteTestDouble::class)
            ->onlyMethods(['getId', 'getStoreId', 'collectTotals', 'addProduct', 'removeItem'])
            ->getMock();
        $quote->method('getId')->willReturn($id);
        $quote->setTestBaseSubtotal($baseSubtotal);
        // Defaults to the same value as base subtotal when a test doesn't care about display
        // currency diverging from base currency; tests asserting the fix pass a different value.
        $quote->setTestSubtotal($displaySubtotal ?? $baseSubtotal);
        $quote->setTestCustomerId($customerId);
        $quote->method('getStoreId')->willReturn($storeId);
        return $quote;
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetEligibilitySumsCascadingTiersAcrossMultipleOffers(): void
    {
        // Offer 1: tier @100 -> +1, tier @300 -> +1 (cumulative -> 2 at subtotal 300)
        // Offer 2: tier @300 -> +1
        $this->stubOffersAndTiers([1, 2], [
            $this->tier(1, 100.0, 1),
            $this->tier(1, 300.0, 1),
            $this->tier(2, 300.0, 1),
        ]);
        $this->stubProducts([$this->product(1, 'SKU-A'), $this->product(2, 'SKU-B')]);
        $this->stubGiftItems([]);

        $quote = $this->quote(300.0);
        $quote->expects(self::atLeastOnce())->method('collectTotals');
        $this->cartRepository->method('get')->willReturnMap([[7, $quote]]);

        $eligibility = $this->management->getEligibility(7);

        self::assertSame(3, $eligibility->getEarnedSlots());
        self::assertSame(0, $eligibility->getUsedSlots());
        self::assertSame(3, $eligibility->getRemainingSlots());
        self::assertEqualsCanonicalizing(['SKU-A', 'SKU-B'], $eligibility->getEligibleSkus());
    }

    /**
     * @return array<string, array{float, int, int}>
     */
    public static function cartsWithAGift(): array
    {
        return [
            'one of three gifts picked' => [300.0, 1, 2],
            'the picked gift is no longer earned' => [50.0, 0, 0],
        ];
    }

    #[AllowMockObjectsWithoutExpectations]
    #[DataProvider('cartsWithAGift')]
    public function testAPickedGiftUsesASlotOnlyWhileItIsEarned(float $subtotal, int $used, int $remaining): void
    {
        $this->stubOffersAndTiers([1], [$this->tier(1, 100.0, 3)]);
        $this->stubProducts([]);
        $this->stubGiftItems([$this->createStub(QuoteGiftItem::class)]);
        $this->cartRepository->method('get')->willReturn($this->quote($subtotal));

        $eligibility = $this->management->getEligibility(7);

        self::assertSame($used, $eligibility->getUsedSlots());
        self::assertSame($remaining, $eligibility->getRemainingSlots());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetEligibilityBelowFirstTierEarnsNothing(): void
    {
        $this->stubOffersAndTiers([1], [$this->tier(1, 100.0, 1)]);
        $this->stubProducts([]);
        $this->stubGiftItems([]);

        $quote = $this->quote(50.0);
        $this->cartRepository->method('get')->willReturn($quote);

        $eligibility = $this->management->getEligibility(7);

        self::assertSame(0, $eligibility->getEarnedSlots());
        self::assertSame([], $eligibility->getEligibleSkus());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetEligibilityReturnsZeroWhenMasterSwitchDisabled(): void
    {
        $this->config = $this->createStub(Config::class);
        $this->config->method('isFreeGiftEnabled')->willReturn(false);
        $this->management = new FreeGiftManagement(
            $this->cartRepository,
            $this->offerCollectionFactory,
            $this->tierCollectionFactory,
            $this->productCollectionFactory,
            $this->giftItemCollectionFactory,
            $this->giftItemFactory,
            $this->giftItemResource,
            $this->eligibilityFactory,
            $this->productRepository,
            $this->userContext,
            $this->config
        );
        $this->stubGiftItems([]);

        $quote = $this->quote(1000.0);
        $this->cartRepository->method('get')->willReturn($quote);

        $eligibility = $this->management->getEligibility(7);

        self::assertSame(0, $eligibility->getEarnedSlots());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetEligibilityThrowsWhenCartBelongsToDifferentCustomer(): void
    {
        $this->userContext->method('getUserId')->willReturn(99);
        $quote = $this->quote(0.0, 7, 5);
        $this->cartRepository->method('get')->willReturn($quote);

        $this->expectException(NoSuchEntityException::class);
        $this->management->getEligibility(7);
    }

    /**
     * Regression test for the IDOR this module's etc/webapi.xml ACL alone can't prevent: an
     * authenticated customer must never be let through onto a cart whose own customer_id is 0
     * (an orphaned guest quote) just because 0 used to be treated as "no owner to compare
     * against" - that integer cartId is a plain auto-increment, guessable by iteration.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testGetEligibilityThrowsWhenCartBelongsToNoOne(): void
    {
        $this->userContext->method('getUserId')->willReturn(99);
        $quote = $this->quote(0.0, 7, 0);
        $this->cartRepository->method('get')->willReturn($quote);

        $this->expectException(NoSuchEntityException::class);
        $this->management->getEligibility(7);
    }

    /**
     * The other half of the regression above: a genuinely anonymous caller (no customer token at
     * all) acting on a genuine guest cart must still be waved through unconditionally - this is
     * the real headless/guest-checkout path (see Test\Integration\FreeGiftManagementScenarioTest),
     * not a hole to close.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testGetEligibilitySucceedsForAnonymousCallerOnAGuestCart(): void
    {
        $this->userContext = $this->createStub(UserContextInterface::class);
        $this->management = new FreeGiftManagement(
            $this->cartRepository,
            $this->offerCollectionFactory,
            $this->tierCollectionFactory,
            $this->productCollectionFactory,
            $this->giftItemCollectionFactory,
            $this->giftItemFactory,
            $this->giftItemResource,
            $this->eligibilityFactory,
            $this->productRepository,
            $this->userContext,
            $this->config
        );
        $this->stubOffersAndTiers([], []);
        $this->stubGiftItems([]);
        $quote = $this->quote(0.0, 7, 0);
        $this->cartRepository->method('get')->willReturn($quote);

        $eligibility = $this->management->getEligibility(7);

        self::assertSame(0, $eligibility->getEarnedSlots());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testSelectGiftsThrowsOnDuplicateSkus(): void
    {
        $this->expectException(InputException::class);
        $this->management->selectGifts(7, $this->selection(['SKU-A', 'SKU-A']));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testSelectGiftsThrowsWhenExceedingEarnedSlots(): void
    {
        $this->stubOffersAndTiers([1], [$this->tier(1, 100.0, 1)]);
        $this->stubProducts([$this->product(1, 'SKU-A')]);
        $this->stubGiftItems([]);

        $quote = $this->quote(150.0);
        $this->cartRepository->method('get')->willReturn($quote);

        $this->expectException(LocalizedException::class);
        $this->management->selectGifts(7, $this->selection(['SKU-A', 'SKU-B']));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testSelectGiftsThrowsOnIneligibleSku(): void
    {
        $this->stubOffersAndTiers([1], [$this->tier(1, 100.0, 2)]);
        $this->stubProducts([$this->product(1, 'SKU-A')]);
        $this->stubGiftItems([]);

        $quote = $this->quote(150.0);
        $this->cartRepository->method('get')->willReturn($quote);

        $this->expectException(InputException::class);
        $this->management->selectGifts(7, $this->selection(['SKU-NOT-IN-POOL']));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testSelectGiftsAddsItemsWithZeroPriceAndPersistsMarkerRows(): void
    {
        $this->stubOffersAndTiers([1], [$this->tier(1, 100.0, 1)]);
        $this->stubProducts([$this->product(1, 'SKU-A')]);
        $this->stubGiftItems([]);

        $quote = $this->quote(150.0);
        $this->cartRepository->method('get')->willReturn($quote);
        $this->cartRepository->expects(self::once())->method('save')->with($quote);

        // The gift option goes on a copy: the repository's own object may still be added as paid.
        $product = $this->createPartialMock(CatalogProductTestDouble::class, ['addCustomOption']);
        $product->expects(self::once())->method('addCustomOption')
            ->with(FreeGiftManagement::GIFT_LINE_OPTION, '1')->willReturnSelf();
        $this->productRepository->method('get')->willReturnMap([['SKU-A', $product]]);

        // setOriginalCustomPrice()/setIsSuperMode() are magic (__call via AbstractModel), not
        // real declared methods — PHPUnit 12 removed addMethods(), the only way to stub those,
        // with no replacement. The TestDoubles give them a real, declared implementation and
        // state is asserted afterward instead of via expects()->with().
        $item = $this->getMockBuilder(QuoteItemTestDouble::class)
            ->onlyMethods(['setCustomPrice', 'getId', 'getProduct'])
            ->getMock();
        $item->expects(self::once())->method('setCustomPrice')->with(0.0)->willReturnSelf();
        $item->method('getId')->willReturn(101);
        $itemProduct = new CatalogProductTestDouble();
        $item->method('getProduct')->willReturn($itemProduct);

        $quote->expects(self::once())->method('addProduct')
            ->with(self::logicalNot(self::identicalTo($product)), 1)->willReturn($item);

        $giftItem = new QuoteGiftItem($this->makeModelContext(), $this->makeRegistry(), $this->makeModelResource());
        $this->giftItemFactory->method('create')->willReturn($giftItem);
        $this->giftItemResource->expects(self::once())->method('save')->with($giftItem);

        $eligibility = $this->management->selectGifts(7, $this->selection(['SKU-A']));

        self::assertSame(1, $eligibility->getEarnedSlots());
        self::assertSame(0.0, $item->getTestOriginalCustomPrice());
        self::assertTrue($itemProduct->getTestIsSuperMode());
        self::assertSame(42, $giftItem->getQuoteId());
        self::assertSame(101, $giftItem->getQuoteItemId());
        self::assertSame(1, $giftItem->getOfferId());
        self::assertSame('SKU-A', $giftItem->getSku());
    }

    /**
     * Regression test: min_subtotal is a plain numeric field with no currency selector - meant
     * as base currency - so eligibility must be computed from the quote's base-currency subtotal,
     * not the display-currency one. A display subtotal above the tier but a base subtotal below
     * it must NOT earn the tier (and vice versa).
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testGetEligibilityUsesBaseSubtotalNotDisplayCurrencySubtotal(): void
    {
        $this->stubOffersAndTiers([1], [$this->tier(1, 100.0, 1)]);
        $this->stubProducts([$this->product(1, 'SKU-A')]);
        $this->stubGiftItems([]);

        // Display-currency subtotal (e.g. EUR) is above the tier, base-currency (e.g. USD) is not.
        $quote = $this->quote(baseSubtotal: 50.0, displaySubtotal: 150.0);
        $this->cartRepository->method('get')->willReturn($quote);

        $eligibility = $this->management->getEligibility(7);

        self::assertSame(0, $eligibility->getEarnedSlots());
        self::assertSame([], $eligibility->getEligibleSkus());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetEligibilityReturnsZeroWhenNoOffersAreEnabled(): void
    {
        $this->stubOffersAndTiers([], []);
        $this->stubGiftItems([]);

        $quote = $this->quote(1000.0);
        $this->cartRepository->method('get')->willReturn($quote);

        $eligibility = $this->management->getEligibility(7);

        self::assertSame(0, $eligibility->getEarnedSlots());
        self::assertSame([], $eligibility->getEligibleSkus());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testSelectGiftsThrowsWhenAddProductReturnsAnErrorString(): void
    {
        $this->stubOffersAndTiers([1], [$this->tier(1, 100.0, 1)]);
        $this->stubProducts([$this->product(1, 'SKU-A')]);
        $this->stubGiftItems([
            new QuoteGiftItem($this->makeModelContext(), $this->makeRegistry(), $this->makeModelResource()),
        ]);

        $quote = $this->quote(150.0);
        $this->cartRepository->method('get')->willReturn($quote);

        $product = $this->createStub(Product::class);
        $this->productRepository->method('get')->willReturnMap([['SKU-A', $product]]);
        $quote->method('addProduct')->willReturn('Not enough stock.');

        // The gift already in the cart stays there, so it must stay counted as a gift.
        $this->giftItemResource->expects(self::never())->method('delete');
        $this->cartRepository->expects(self::never())->method('save');
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('Could not add gift "SKU-A" to the cart: Not enough stock.');
        $this->management->selectGifts(7, $this->selection(['SKU-A']));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testSelectGiftsRemovesStaleMarkerRowEvenWhenQuoteItemAlreadyGone(): void
    {
        $this->stubOffersAndTiers([1], [$this->tier(1, 100.0, 1)]);
        $this->stubProducts([$this->product(1, 'SKU-A')]);

        $staleRow = new QuoteGiftItem($this->makeModelContext(), $this->makeRegistry(), $this->makeModelResource());
        $staleRow->setQuoteItemId(999);
        $secondRow = new QuoteGiftItem($this->makeModelContext(), $this->makeRegistry(), $this->makeModelResource());
        $secondRow->setQuoteItemId(998);
        $this->stubGiftItems([$staleRow, $secondRow]);

        $quote = $this->quote(150.0);
        $this->cartRepository->method('get')->willReturn($quote);
        $removed = [];
        $quote->method('removeItem')->willReturnCallback(
            static function (int $itemId) use (&$removed): never {
                $removed[] = $itemId;
                throw new \Exception('item already gone');
            }
        );

        // The stale marker rows must still be deleted even though removeItem() failed.
        $deleted = [];
        $this->giftItemResource->method('delete')->willReturnCallback(
            function (QuoteGiftItem $row) use (&$deleted): QuoteGiftItemResource {
                $deleted[] = $row->getQuoteItemId();

                return $this->giftItemResource;
            }
        );

        $product = $this->createStub(Product::class);
        $this->productRepository->method('get')->willReturnMap([['SKU-A', $product]]);

        $item = $this->getMockBuilder(QuoteItemTestDouble::class)
            ->onlyMethods(['setCustomPrice', 'getId', 'getProduct'])
            ->getMock();
        $item->method('setCustomPrice')->willReturnSelf();
        $item->method('getId')->willReturn(101);
        $itemProduct = new CatalogProductTestDouble();
        $item->method('getProduct')->willReturn($itemProduct);
        $quote->method('addProduct')->willReturn($item);

        $newGiftItem = new QuoteGiftItem($this->makeModelContext(), $this->makeRegistry(), $this->makeModelResource());
        $this->giftItemFactory->method('create')->willReturn($newGiftItem);

        $this->management->selectGifts(7, $this->selection(['SKU-A']));

        self::assertSame([999, 998], $removed);
        self::assertSame([999, 998], $deleted);
    }
}
