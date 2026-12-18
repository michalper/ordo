<?php
declare(strict_types=1);

namespace Ordo\Automation\Controller\Cart;

use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Message\ManagerInterface;
use Magento\Framework\UrlInterface;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use Ordo\Automation\Model\AbandonedCart\CartRestoreToken;

/**
 * Where the abandoned cart email's "Return to cart" button lands (see CartRestoreToken).
 *
 * - A guest's cart is put back into this browser's session, then the cart page opens.
 * - A customer account's cart is never opened by the link alone: the visitor is asked to sign in,
 *   and Magento then loads the account's cart itself. The link only proves someone has the email,
 *   not that they may use the account.
 * - A visitor already signed in keeps their own cart; the link doesn't swap it for a guest one.
 * - An invalid or expired link, or a cart that was ordered or emptied since, opens the normal
 *   cart page with a short explanation.
 */
class Restore implements HttpGetActionInterface
{
    public function __construct(
        private readonly RequestInterface $request,
        private readonly RedirectFactory $redirectFactory,
        private readonly CartRestoreToken $cartRestoreToken,
        private readonly CartRepositoryInterface $cartRepository,
        private readonly CheckoutSession $checkoutSession,
        private readonly CustomerSession $customerSession,
        private readonly ManagerInterface $messageManager,
        private readonly UrlInterface $urlBuilder
    ) {
    }

    public function execute(): Redirect
    {
        $token = $this->request->getParam('token');
        $quote = is_string($token) ? $this->findRestorableQuote($token) : null;
        if (!$quote instanceof Quote) {
            $this->messageManager->addNoticeMessage(
                __('This cart link has expired or the cart is no longer available.')
            );

            return $this->redirectTo('checkout/cart');
        }

        $quoteCustomerId = is_numeric($quote->getCustomerId()) ? (int) $quote->getCustomerId() : 0;
        if ($quoteCustomerId > 0) {
            if ((int) $this->customerSession->getCustomerId() === $quoteCustomerId) {
                return $this->redirectTo('checkout/cart');
            }
            $this->customerSession->setBeforeAuthUrl($this->urlBuilder->getUrl('checkout/cart'));
            $this->messageManager->addNoticeMessage(__('Sign in to see the cart you saved.'));

            return $this->redirectTo('customer/account/login');
        }

        if (!$this->customerSession->isLoggedIn()) {
            $this->checkoutSession->replaceQuote($quote);
        }

        return $this->redirectTo('checkout/cart');
    }

    private function findRestorableQuote(string $token): ?Quote
    {
        $quoteId = $this->cartRestoreToken->resolve($token);
        if ($quoteId === null) {
            return null;
        }

        try {
            $quote = $this->cartRepository->get($quoteId);
        } catch (NoSuchEntityException) {
            return null;
        }

        if (!$quote instanceof Quote || !$quote->getIsActive() || (int) $quote->getItemsCount() === 0) {
            return null;
        }

        return $quote;
    }

    private function redirectTo(string $path): Redirect
    {
        return $this->redirectFactory->create()->setPath($path);
    }
}
