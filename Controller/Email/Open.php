<?php
declare(strict_types=1);

namespace Ordo\Automation\Controller\Email;

use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Raw;
use Magento\Framework\Controller\Result\RawFactory;
use Ordo\Automation\Model\Email\EmailEngagementRecorder;
use Ordo\Automation\Model\Email\TrackedLinkBuilder;

/**
 * The invisible image in a tracked email (Model\Email\TrackedLinkBuilder). Always answers with the
 * image, so an unknown address looks the same as a known one.
 */
class Open implements HttpGetActionInterface
{
    /** A transparent 1x1 GIF. */
    private const string IMAGE = "GIF89a\x01\x00\x01\x00\x80\x00\x00\x00\x00\x00\xff\xff\xff\x21\xf9\x04\x01\x00\x00\x00\x00"
        . "\x2c\x00\x00\x00\x00\x01\x00\x01\x00\x00\x02\x02\x44\x01\x00\x3b";

    public function __construct(
        private readonly RequestInterface $request,
        private readonly RawFactory $resultRawFactory,
        private readonly EmailEngagementRecorder $emailEngagementRecorder
    ) {
    }

    public function execute(): Raw
    {
        $messageId = $this->request->getParam(TrackedLinkBuilder::PARAM_MESSAGE);
        $this->emailEngagementRecorder->recordOpened(is_string($messageId) ? $messageId : '');

        $result = $this->resultRawFactory->create();
        $result->setHeader('Content-Type', 'image/gif', true);
        $result->setHeader('Cache-Control', 'no-cache, no-store, must-revalidate', true);

        return $result->setContents(self::IMAGE);
    }
}
