<?php
declare(strict_types=1);

namespace Ordo\Automation\Controller\Adminhtml\Segment;

use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\User\Model\Authorization\AdminSessionUserContext;
use Ordo\Automation\Model\Segment\SegmentCountPreview;

/**
 * "Count customers" on a segment form with unsaved changes. Only queues the count and answers with a
 * token; the page then asks CountPreviewStatus for the result.
 */
class CountPreview extends AbstractSegmentAction implements HttpPostActionInterface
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
        $segmentId = $this->getRequest()->getParam('segment_id');
        $definition = $this->getRequest()->getParam('definition');
        $decoded = is_string($definition) ? json_decode($definition, true) : null;
        $result = $this->resultJsonFactory->create();

        if (!is_array($decoded)) {
            return $result->setHttpResponseCode(400)->setData(['status' => SegmentCountPreview::STATUS_FAILED]);
        }

        return $result->setData([
            'status' => SegmentCountPreview::STATUS_QUEUED,
            'token' => $this->segmentCountPreview->request(
                (int) $this->userContext->getUserId(),
                is_numeric($segmentId) ? (int) $segmentId : 0,
                $decoded
            ),
        ]);
    }
}
