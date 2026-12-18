<?php
declare(strict_types=1);

namespace Ordo\Automation\Controller\Track;

use Magento\Framework\App\Action\Action;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\HTTP\PhpEnvironment\RemoteAddress;
use Magento\Newsletter\Model\Subscriber;
use Magento\Newsletter\Model\SubscriberFactory;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\Track\EmailCaptureRateLimiter;
use Ordo\Automation\Model\VisitorTagManager;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Public, unauthenticated endpoint - called by the email-capture popup
 * (view/frontend/web/js/tracker.js's startEmailCaptureTimer()/renderEmailCapture()) once a
 * visitor submits an email. Same trust model as Controller\Track\Event's own doc comment: no
 * CSRF token, callable by anonymous visitors with no session/form key yet.
 *
 * Rate-limited per IP (Model\Track\EmailCaptureRateLimiter, same CacheWindowCounter shape as
 * Model\Approval\ApprovalRateLimiter) - without it, a script could repeatedly POST any victim's
 * email address to flood their inbox with real newsletter-confirmation emails ("newsletter
 * bombing"), since subscribe() below is a real Magento\Newsletter\Model\Subscriber call, not a
 * no-op.
 *
 * Subscribes through Magento's own real Magento\Newsletter\Model\Subscriber - not a new
 * subscription mechanism, so this respects a store's existing newsletter config (confirmation
 * email requirement, etc.) exactly like the storefront's own newsletter signup form would.
 *
 * Double opt-in is Magento's own: with Customers → Newsletter → "Need to Confirm" on, subscribe()
 * leaves the address unconfirmed (STATUS_NOT_ACTIVE) and Magento emails the confirmation link.
 * The response then says `confirm: true`, so the popup tells the visitor to check their inbox
 * instead of just closing - otherwise most of those confirmations are never clicked.
 *
 * Also tags the visitor via the existing VisitorTagManager (`newsletter_signup`) - this fires
 * "ordo_visitor_tag_added" (see that class's own doc comment), which
 * Observer\DispatchVisitorTagAddedCampaigns already dispatches as a `visitor_tag_added` campaign
 * trigger. Zero new campaign-engine plumbing: a store builds "what happens after someone signs
 * up" (send a welcome email, apply a discount tag, …) entirely with the existing trigger the same
 * way any other visitor tag already works, see ADR 0043.
 */
class EmailCapture extends Action implements HttpPostActionInterface, CsrfAwareActionInterface
{
    private const string NEWSLETTER_SIGNUP_TAG = 'newsletter_signup';

    public function __construct(
        Context $context,
        private readonly JsonFactory $resultJsonFactory,
        private readonly Config $config,
        private readonly SubscriberFactory $subscriberFactory,
        private readonly VisitorTagManager $visitorTagManager,
        private readonly EmailCaptureRateLimiter $rateLimiter,
        private readonly RemoteAddress $remoteAddress,
        private readonly LoggerInterface $logger
    ) {
        parent::__construct($context);
    }

    public function execute()
    {
        $result = $this->resultJsonFactory->create();

        if (!$this->config->isEmailCaptureEnabled()) {
            return $result->setData(['ok' => false, 'reason' => 'disabled']);
        }

        if (!$this->rateLimiter->isAllowed((string) $this->remoteAddress->getRemoteAddress())) {
            return $result->setData(['ok' => false, 'reason' => 'rate_limited']);
        }

        $visitorId = $this->getRequest()->getParam('visitor_id');
        $visitorId = is_string($visitorId) ? $visitorId : '';
        $email = $this->getRequest()->getParam('email');
        $email = is_string($email) ? trim($email) : '';

        if ($visitorId === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return $result->setData(['ok' => false, 'reason' => 'invalid_payload']);
        }

        try {
            $subscriber = $this->subscriberFactory->create();
            $subscriber->subscribe($email);
        } catch (Throwable $e) {
            $this->logger->error(sprintf('Ordo_Automation: email capture subscribe failed: %s', $e->getMessage()));
            return $result->setData(['ok' => false, 'reason' => 'subscribe_failed']);
        }

        $this->visitorTagManager->addTag($visitorId, self::NEWSLETTER_SIGNUP_TAG);

        if ((int) $subscriber->getStatus() === Subscriber::STATUS_NOT_ACTIVE) {
            return $result->setData(['ok' => true, 'confirm' => true]);
        }

        return $result->setData(['ok' => true]);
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
