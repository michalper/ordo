<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Catalog\Api\Data\ProductInterfaceFactory;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Type;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\State;
use Magento\Framework\ObjectManagerInterface;
use Magento\Framework\Registry;
use Magento\Quote\Api\CartManagementInterface;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Store\Model\StoreManagerInterface;
use Ordo\Automation\Controller\Cart\Restore;
use Ordo\Automation\Model\AbandonedCart\CartRestoreToken;
use PHPUnit\Framework\TestCase;

/**
 * The cart restore link with real DI: signed with this installation's own key, and the
 * controller putting a guest's cart back into the checkout session.
 */
class CartRestoreLinkTest extends TestCase
{
    private static ObjectManagerInterface $objectManager;

    private ?int $cartId = null;

    private ?string $sku = null;

    public static function setUpBeforeClass(): void
    {
        require_once BP . '/app/bootstrap.php';
        self::$objectManager = Bootstrap::create(BP, $_SERVER)->getObjectManager();
        self::$objectManager->get(State::class)->setAreaCode('frontend');
        // Deleting the test product outside the admin area needs this.
        self::$objectManager->get(Registry::class)->register('isSecureArea', true);
    }

    protected function tearDown(): void
    {
        if ($this->cartId !== null) {
            $cartRepository = self::$objectManager->get(CartRepositoryInterface::class);
            $cartRepository->delete($cartRepository->get($this->cartId));
        }
        if ($this->sku !== null) {
            self::$objectManager->get(ProductRepositoryInterface::class)->deleteById($this->sku);
        }
    }

    public function testALinkForOneCartDoesNotOpenAnother(): void
    {
        $token = self::$objectManager->get(CartRestoreToken::class);
        $issued = $token->generate(1001);

        self::assertSame(1001, $token->resolve($issued));
        self::assertNull($token->resolve('1002' . substr($issued, 4)));
    }

    public function testTheLinkPutsAGuestCartBackIntoTheSession(): void
    {
        $this->sku = 'ordo-cart-restore-' . bin2hex(random_bytes(4));
        $this->cartId = $this->createGuestCartWithProduct($this->createSimpleProduct($this->sku));
        $issued = self::$objectManager->get(CartRestoreToken::class)->generate($this->cartId);

        $request = self::$objectManager->get(RequestInterface::class);
        $request->setParams(['token' => $issued]);
        self::$objectManager->create(Restore::class)->execute();

        self::assertSame($this->cartId, (int) self::$objectManager->get(CheckoutSession::class)->getQuoteId());
    }

    private function createSimpleProduct(string $sku): ProductInterface
    {
        $product = self::$objectManager->get(ProductInterfaceFactory::class)->create();
        $product->setTypeId(Type::TYPE_SIMPLE);
        $product->setAttributeSetId(4);
        $product->setSku($sku);
        $product->setName('Ordo Cart Restore Test Product ' . $sku);
        $product->setPrice(10.0);
        $product->setWebsiteIds([(int) self::$objectManager->get(StoreManagerInterface::class)->getWebsite()->getId()]);
        $product->setStatus(Status::STATUS_ENABLED);
        $product->setVisibility(Visibility::VISIBILITY_BOTH);
        $product->setStockData(['use_config_manage_stock' => 1, 'qty' => 100, 'is_in_stock' => 1]);

        return self::$objectManager->get(ProductRepositoryInterface::class)->save($product);
    }

    private function createGuestCartWithProduct(ProductInterface $product): int
    {
        $cartId = (int) self::$objectManager->get(CartManagementInterface::class)->createEmptyCart();
        $cartRepository = self::$objectManager->get(CartRepositoryInterface::class);
        $quote = $cartRepository->get($cartId);
        $quote->addProduct($product, 1);
        $quote->collectTotals();
        $cartRepository->save($quote);

        return $cartId;
    }
}
