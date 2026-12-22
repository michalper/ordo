<?php
declare(strict_types=1);

namespace Ordo\Automation\Controller\Adminhtml\Segment;

use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\JsonFactory;
use Ordo\Automation\Model\Segment\AudienceSizeRecountState;

/**
 * Polled by the segment edit page while an audience size recount is queued/running: returns
 * {status, size, computed_at} from one primary-key read of the segment row - no resolving, so
 * polling every few seconds costs next to nothing.
 */
class AudienceSizeStatus extends AbstractSegmentAction implements HttpGetActionInterface
{
    public function __construct(
        Context $context,
        private readonly JsonFactory $resultJsonFactory,
        private readonly AudienceSizeRecountState $recountState
    ) {
        parent::__construct($context);
    }

    public function execute()
    {
        $param = $this->getRequest()->getParam('segment_id');
        $segmentId = is_numeric($param) ? (int) $param : 0;
        $result = $this->resultJsonFactory->create();

        $status = $segmentId > 0 ? $this->recountState->getStatus($segmentId) : null;
        if ($status === null) {
            return $result->setHttpResponseCode(404)
                ->setData(['error' => (string) __('This segment no longer exists.')]);
        }

        return $result->setData($status);
    }
}
