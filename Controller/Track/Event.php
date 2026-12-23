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
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\Track\VisitorEventRecorder;
use Ordo\Automation\Model\Track\VisitorIdentityResolver;

/**
 * Public, unauthenticated endpoint the frontend JS tracker (view/frontend/web/js/tracker.js)
 * posts to.
 *
 * CSRF is only skipped for anonymous requests (no session/form key exists yet, same trust model
 * as any third-party "pixel" tracking endpoint) - delegated to VisitorIdentityResolver, same as
 * every other Controller\Track\* endpoint. A LOGGED-IN request is checked against Origin/Referer:
 * this write binds an attacker-chosen event_type/event_key to the real, authenticated
 * customer_id, and VisitorAggregator (triggered once the threshold is crossed) tags that
 * customer's account from it - a first-class input to this module's own campaign/segment
 * targeting and ad-audience sync. Without the check, a forged cross-site POST could silently
 * steer which automated campaign a real customer lands in.
 */
class Event extends Action implements HttpPostActionInterface, CsrfAwareActionInterface
{
    public function __construct(
        Context $context,
        private readonly JsonFactory $resultJsonFactory,
        private readonly VisitorEventRecorder $visitorEventRecorder,
        private readonly VisitorIdentityResolver $visitorIdentityResolver,
        private readonly Config $config
    ) {
        parent::__construct($context);
    }

    public function execute()
    {
        $result = $this->resultJsonFactory->create();

        if (!$this->config->isTrackingEnabled()) {
            return $result->setData(['ok' => false, 'reason' => 'tracking_disabled']);
        }

        $visitorId = $this->visitorIdentityResolver->resolveVisitorIdFromParam($this->getRequest());
        $eventType = $this->getRequest()->getParam('event_type');
        $eventType = is_string($eventType) ? $eventType : '';
        $eventKey = $this->getRequest()->getParam('event_key');
        $eventKey = is_scalar($eventKey) ? (string) $eventKey : null;

        $customerId = $this->visitorIdentityResolver->resolveCustomerId();
        if (!$this->visitorEventRecorder->record($visitorId, $eventType, $eventKey, $customerId)) {
            return $result->setData(['ok' => false, 'reason' => 'invalid_payload']);
        }

        return $result->setData(['ok' => true]);
    }

    public function createCsrfValidationException(RequestInterface $request): ?InvalidRequestException
    {
        return null;
    }

    public function validateForCsrf(RequestInterface $request): ?bool
    {
        return $this->visitorIdentityResolver->validateForCsrf($request);
    }
}
