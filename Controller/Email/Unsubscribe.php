<?php
declare(strict_types=1);

namespace Ordo\Automation\Controller\Email;

use Magento\Framework\App\Action\Action;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\View\Element\Template;
use Magento\Framework\View\Result\Page;
use Ordo\Automation\Model\ConsentManager;
use Ordo\Automation\Model\Email\GuestUnsubscribe;
use Ordo\Automation\Model\Email\UnsubscribeToken;
use Ordo\Automation\Model\Email\UnsubscribeTokenManager;

/**
 * The no-login, one-click unsubscribe endpoint every send_email footer link and
 * List-Unsubscribe header (Model\Email\UnsubscribeContext, Plugin\Email\
 * EmailMessageUnsubscribeHeaderPlugin) points at - see docs/adr/0058-email-one-click-unsubscribe.md.
 *
 * GET (a human clicking the footer link) only shows a page with a button; POST unsubscribes, from
 * that button or from a mail client's own one-click button (RFC 8058's List-Unsubscribe-Post).
 * Mail scanners open every link in a message, so a GET that unsubscribed would opt out customers
 * who never clicked - the same reason Controller\Approval\AbstractApprovalAction asks first.
 *
 * Deliberately NOT rate-limited the way Model\Approval\ApprovalRateLimiter guards the order-
 * approval endpoints - see the token's own docblock for why it can't be brute-forced in any
 * meaningful window (a 256-bit HMAC, not a guessable value), and unlike approving someone else's
 * order, an attacker successfully unsubscribing a customer early from marketing email isn't a
 * real security incident worth throttling against.
 *
 * Renders a plain confirmation page directly rather than redirecting to the storefront home page
 * the way Controller\Approval's own redirectHome() does - the whole point of this endpoint is
 * that it works for a logged-out recipient with no account/session context at all, and a
 * dedicated page says what happened without bouncing through an unrelated page first.
 */
class Unsubscribe extends Action implements HttpGetActionInterface, HttpPostActionInterface, CsrfAwareActionInterface
{
    public function __construct(
        Context $context,
        private readonly UnsubscribeTokenManager $tokenManager,
        private readonly ConsentManager $consentManager,
        private readonly GuestUnsubscribe $guestUnsubscribe
    ) {
        parent::__construct($context);
    }

    public function execute()
    {
        $token = $this->getRequest()->getParam('token');
        $token = is_string($token) ? $token : '';

        $payload = $this->tokenManager->resolve($token);
        $valid = $payload instanceof UnsubscribeToken || $this->guestUnsubscribe->isValid($token);
        if ($valid && $this->isPostRequest()) {
            $valid = $this->unsubscribe($payload, $token);
        }

        if (!$valid) {
            $this->messageManager->addErrorMessage(
                __('This unsubscribe link is invalid.')
            );
        } elseif ($this->isPostRequest()) {
            $this->messageManager->addSuccessMessage(
                __('You have been unsubscribed and will no longer receive marketing email.')
            );
        }

        /** @var Page $resultPage */
        $resultPage = $this->resultFactory->create(ResultFactory::TYPE_PAGE);
        $resultPage->getConfig()->getTitle()->set((string) __('Email Preferences'));
        if ($valid && !$this->isPostRequest()) {
            $block = $resultPage->getLayout()->getBlock('ordo.email.unsubscribe');
            if ($block instanceof Template) {
                $block->setData('token', $token);
            }
        }

        return $resultPage;
    }

    private function unsubscribe(?UnsubscribeToken $payload, string $token): bool
    {
        if (!$payload instanceof UnsubscribeToken) {
            return $this->guestUnsubscribe->unsubscribe($token);
        }

        $this->consentManager->setConsent(
            $payload->customerId,
            $payload->channel,
            false,
            // Matches ordo_customer_consent_log's own db_schema.xml column comment, which
            // already names this exact value as the convention for a source string.
            'unsubscribe_link'
        );

        return true;
    }

    private function isPostRequest(): bool
    {
        $request = $this->getRequest();

        return $request instanceof Http && $request->isPost();
    }

    public function createCsrfValidationException(RequestInterface $request): ?InvalidRequestException
    {
        return null;
    }

    public function validateForCsrf(RequestInterface $request): ?bool
    {
        return true;
    }
}
