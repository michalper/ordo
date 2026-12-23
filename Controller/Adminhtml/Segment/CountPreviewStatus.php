<?php
declare(strict_types=1);

namespace Ordo\Automation\Controller\Adminhtml\Segment;

use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\User\Model\Authorization\AdminSessionUserContext;
use Ordo\Automation\Model\Segment\SegmentCountPreview;

/**
 * Polled by the segment form while CountPreview's count is waiting or running: one primary-key read.
 */
class CountPreviewStatus extends AbstractSegmentAction implements HttpGetActionInterface
{
    public function __construct(
        Context $context,
        private readonly JsonFactory $resultJsonFactory,
        private readonly SegmentCountPreview $segmentCountPreview,
        private readonly AdminSessionUserContext $userContext
    ) {
        parent::__construct($context);
    }

    public function execute()
    {
        $token = $this->getRequest()->getParam('token');
        $status = $this->segmentCountPreview->getStatus(
            (int) $this->userContext->getUserId(),
            is_string($token) ? $token : ''
        );

        return $this->resultJsonFactory->create()->setData(
            $status ?? ['status' => SegmentCountPreview::STATUS_FAILED, 'size' => null]
        );
    }
}
