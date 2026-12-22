<?php
declare(strict_types=1);

namespace Ordo\Automation\Controller\Adminhtml\Segment;

use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\JsonFactory;
use Ordo\Automation\Model\Queue\SegmentAudienceSizePublisher;
use Ordo\Automation\Model\Segment\AudienceSizeRecountState;

/**
 * The segment edit page's "Refresh" button (view/adminhtml/web/js/segment-audience-size.js).
 * Never counts inside the request - a count can take minutes on a big store. It only asks for a
 * recount (SegmentAudienceSizePublisher: one conditional UPDATE, plus publishing the message when
 * this click is the one that queued it) and answers straight away; the page then polls
 * AudienceSizeStatus until the queue consumer has stored the new count.
 *
 * When nothing was queued (already queued/running, or counted within the cooldown) the answer is
 * the segment's current stored status/size, one primary-key read. POST with the admin form key
 * because it changes the segment's state.
 */
class AudienceSize extends AbstractSegmentAction implements HttpPostActionInterface
{
    public function __construct(
        Context $context,
        private readonly JsonFactory $resultJsonFactory,
        private readonly SegmentAudienceSizePublisher $segmentAudienceSizePublisher,
        private readonly AudienceSizeRecountState $recountState
    ) {
        parent::__construct($context);
    }

    public function execute()
    {
        $param = $this->getRequest()->getParam('segment_id');
        $segmentId = is_numeric($param) ? (int) $param : 0;
        $result = $this->resultJsonFactory->create();

        if ($segmentId > 0 && $this->segmentAudienceSizePublisher->request($segmentId)) {
            return $result->setData(['status' => AudienceSizeRecountState::STATUS_QUEUED]);
        }

        $status = $segmentId > 0 ? $this->recountState->getStatus($segmentId) : null;
        if ($status === null) {
            return $result->setHttpResponseCode(404)
                ->setData(['error' => (string) __('This segment no longer exists.')]);
        }

        return $result->setData($status);
    }
}
