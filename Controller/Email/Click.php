<?php
declare(strict_types=1);

namespace Ordo\Automation\Controller\Email;

use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\Result\RedirectFactory;
use Ordo\Automation\Model\Email\EmailEngagementRecorder;
use Ordo\Automation\Model\Email\TrackedLinkBuilder;

/**
 * A link in a tracked email (Model\Email\TrackedLinkBuilder): saves the click and sends the
 * customer on. Without a valid signature it leads to the store's home page, never to the address
 * given.
 */
class Click implements HttpGetActionInterface
{
    public function __construct(
        private readonly RequestInterface $request,
        private readonly RedirectFactory $resultRedirectFactory,
        private readonly TrackedLinkBuilder $trackedLinkBuilder,
        private readonly EmailEngagementRecorder $emailEngagementRecorder
    ) {
    }

    public function execute(): Redirect
    {
        $messageId = $this->param(TrackedLinkBuilder::PARAM_MESSAGE);
        $url = $this->param(TrackedLinkBuilder::PARAM_URL);

        $result = $this->resultRedirectFactory->create();
        $result->setHeader('Cache-Control', 'no-cache, no-store, must-revalidate', true);
        if (!$this->trackedLinkBuilder->isValid($messageId, $url, $this->param(TrackedLinkBuilder::PARAM_SIGNATURE))) {
            return $result->setPath('');
        }

        $this->emailEngagementRecorder->recordClicked($messageId, $url);

        return $result->setUrl($url);
    }

    private function param(string $name): string
    {
        $value = $this->request->getParam($name);

        return is_string($value) ? $value : '';
    }
}
