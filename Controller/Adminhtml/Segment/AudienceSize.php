<?php
declare(strict_types=1);

namespace Ordo\Automation\Controller\Adminhtml\Segment;

use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\JsonFactory;
use Ordo\Automation\Model\ResourceModel\Segment as SegmentResource;
use Ordo\Automation\Model\Segment\SegmentAudienceSizeRecalculator;
use Ordo\Automation\Model\SegmentFactory;

/**
 * Backs the "Estimated audience size" counter on the segment edit page
 * (view/adminhtml/web/js/segment-audience-size.js) - re-resolves the segment's already-*saved*
 * conditions and returns the count, triggered only by an explicit refresh click rather than on
 * every keystroke while editing conditions: resolving runs one or more real DB aggregate queries
 * per condition, and unsaved, in-progress edits aren't in the DB for it to see anyway.
 *
 * The fresh count is also stored on the segment (SegmentAudienceSizeRecalculator, the same code
 * the hourly cron runs), so the segment grid's cached column catches up right away instead of
 * waiting for the next cron pass. That write is why this is POST (with the admin form key), not GET.
 */
class AudienceSize extends AbstractSegmentAction implements HttpPostActionInterface
{
    public function __construct(
        Context $context,
        private readonly JsonFactory $resultJsonFactory,
        private readonly SegmentFactory $segmentFactory,
        private readonly SegmentResource $segmentResource,
        private readonly SegmentAudienceSizeRecalculator $segmentAudienceSizeRecalculator
    ) {
        parent::__construct($context);
    }

    public function execute()
    {
        $segmentId = (int) $this->getRequest()->getParam('segment_id');
        $result = $this->resultJsonFactory->create();

        $segment = $this->segmentFactory->create();
        if ($segmentId > 0) {
            $this->segmentResource->load($segment, $segmentId);
        }

        if (!$segment->getEntityId()) {
            return $result->setData(['count' => 0]);
        }

        return $result->setData(['count' => $this->segmentAudienceSizeRecalculator->recalculateSegment($segment)]);
    }
}
