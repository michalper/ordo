<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Controller\Cart;

use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Message\ManagerInterface;
use Magento\Framework\UrlInterface;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use Ordo\Automation\Controller\Cart\Restore;
use Ordo\Automation\Model\AbandonedCart\CartRestoreToken;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
class RestoreTest extends TestCase
{
    private CheckoutSession&MockObject $checkoutSession;
    private CustomerSession&MockObject $customerSession;
    private ManagerInterface&MockObject $messageManager;
    private CartRepositoryInterface&MockObject $cartRepository;
    private ?string $redirectedTo = null;

    protected function setUp(): void
    {
        $this->checkoutSession = $this->createMock(CheckoutSession::class);
        $this->customerSession = $this->createMock(CustomerSession::class);
        $this->messageManager = $this->createMock(ManagerInterface::class);
        $this->cartRepository = $this->createMock(CartRepositoryInterface::class);
    }

    public function testAGuestCartIsPutBackIntoThisBrowserAndTheCartOpens(): void
    {
        $quote = $this->quote(customerId: null);
        $this->cartRepository->method('get')->with(42)->willReturn($quote);
        $this->customerSession->method('isLoggedIn')->willReturn(false);
        $this->checkoutSession->expects(self::once())->method('replaceQuote')->with($quote);
        $this->messageManager->expects(self::never())->method('addNoticeMessage');

        $this->controller()->execute();

        self::assertSame('checkout/cart', $this->redirectedTo);
    }

    /**
     * Someone already signed in keeps their own cart: a guest link must not swap it out.
     */
    public function testASignedInVisitorKeepsTheirOwnCart(): void
    {
        $this->cartRepository->method('get')->willReturn($this->quote(customerId: null));
        $this->customerSession->method('isLoggedIn')->willReturn(true);
        $this->checkoutSession->expects(self::never())->method('replaceQuote');

        $this->controller()->execute();

        self::assertSame('checkout/cart', $this->redirectedTo);
    }

    /**
     * An account's cart opens only after signing in to that account; the link alone never does.
     */
    public function testAnAccountsCartAsksToSignInFirst(): void
    {
        $this->cartRepository->method('get')->willReturn($this->quote(customerId: 7));
        $this->customerSession->method('getCustomerId')->willReturn(null);
        $this->checkoutSession->expects(self::never())->method('replaceQuote');
        $this->customerSession->expects(self::once())->method('setBeforeAuthUrl')->with('https://shop.example/checkout/cart/');
        $this->messageManager->expects(self::once())->method('addNoticeMessage')
            ->with(self::callback(fn ($m) => (string) $m === 'Sign in to see the cart you saved.'));

        $this->controller()->execute();

        self::assertSame('customer/account/login', $this->redirectedTo);
    }

    public function testTheAccountOwnerAlreadySignedInGoesStraightToTheCart(): void
    {
        $this->cartRepository->method('get')->willReturn($this->quote(customerId: 7));
        $this->customerSession->method('getCustomerId')->willReturn(7);
        $this->checkoutSession->expects(self::never())->method('replaceQuote');
        $this->customerSession->expects(self::never())->method('setBeforeAuthUrl');

        $this->controller()->execute();

        self::assertSame('checkout/cart', $this->redirectedTo);
    }

    /**
     * @return array<string, array{string, bool, int, bool}>
     */
    public static function unusableProvider(): array
    {
        return [
            'invalid or expired link' => ['bad-token', true, 2, true],
            'cart already ordered' => ['good-token', false, 2, true],
            'cart emptied' => ['good-token', true, 0, true],
            'cart deleted' => ['good-token', true, 2, false],
        ];
    }

    #[DataProvider('unusableProvider')]
    public function testAnUnusableLinkOpensTheCartPageWithAnExplanation(
        string $token,
        bool $active,
        int $itemsCount,
        bool $exists
    ): void {
        if ($exists) {
            $this->cartRepository->method('get')->willReturn($this->quote(null, $active, $itemsCount));
        } else {
            $this->cartRepository->method('get')->willThrowException(new NoSuchEntityException());
        }
        $this->checkoutSession->expects(self::never())->method('replaceQuote');
        $this->messageManager->expects(self::once())->method('addNoticeMessage')->with(self::callback(
            fn ($m) => (string) $m === 'This cart link has expired or the cart is no longer available.'
        ));

        $this->controller($token)->execute();

        self::assertSame('checkout/cart', $this->redirectedTo);
    }

    private function controller(string $token = 'good-token'): Restore
    {
        $request = $this->createStub(RequestInterface::class);
        $request->method('getParam')->willReturnMap([['token', null, $token]]);

        $cartRestoreToken = $this->createStub(CartRestoreToken::class);
        $cartRestoreToken->method('resolve')->willReturnMap([['good-token', null, 42], ['bad-token', null, null]]);

        $redirect = $this->createStub(Redirect::class);
        $redirect->method('setPath')->willReturnCallback(function (string $path) use ($redirect) {
            $this->redirectedTo = $path;

            return $redirect;
        });
        $redirectFactory = $this->createStub(RedirectFactory::class);
        $redirectFactory->method('create')->willReturn($redirect);

        $urlBuilder = $this->createStub(UrlInterface::class);
        $urlBuilder->method('getUrl')->willReturnMap([['checkout/cart', null, 'https://shop.example/checkout/cart/']]);

        return new Restore(
            $request,
            $redirectFactory,
            $cartRestoreToken,
            $this->cartRepository,
            $this->checkoutSession,
            $this->customerSession,
            $this->messageManager,
            $urlBuilder
        );
    }

    private function quote(?int $customerId, bool $active = true, int $itemsCount = 2): Quote
    {
        // A real Quote without its constructor: these getters are Magento's magic data getters,
        // which a stub can't configure.
        $quote = (new \ReflectionClass(Quote::class))->newInstanceWithoutConstructor();
        $quote->setData(['customer_id' => $customerId, 'is_active' => (int) $active, 'items_count' => $itemsCount]);

        return $quote;
    }
}
