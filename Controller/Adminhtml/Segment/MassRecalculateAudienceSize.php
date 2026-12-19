<?php
declare(strict_types=1);

namespace Ordo\Automation\Controller\Adminhtml\Segment;

use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Ui\Component\MassAction\Filter;
use Ordo\Automation\Model\Queue\SegmentAudienceSizePublisher;
use Ordo\Automation\Model\ResourceModel\Segment\CollectionFactory as SegmentCollectionFactory;

/**
 * Grid mass action that queues an audience size recount for each selected segment
 * (SegmentAudienceSizePublisher) and returns straight away - the queue consumer does the counting
 * and the grid shows the new size once it is stored. Segments already queued/running or counted
 * within the cooldown are skipped, and the message says how many. Reads only the selected ids,
 * never loads the segments themselves.
 */
class MassRecalculateAudienceSize extends AbstractSegmentAction implements HttpPostActionInterface
{
    public function __construct(
        Context $context,
        private readonly Filter $filter,
        private readonly SegmentCollectionFactory $segmentCollectionFactory,
        private readonly SegmentAudienceSizePublisher $segmentAudienceSizePublisher
    ) {
        parent::__construct($context);
    }

    public function execute()
    {
        $segmentIds = array_map(
            static fn (mixed $segmentId): int => is_numeric($segmentId) ? (int) $segmentId : 0,
            $this->filter->getCollection($this->segmentCollectionFactory->create())->getAllIds()
        );

        $queued = 0;
        foreach ($segmentIds as $segmentId) {
            if ($this->segmentAudienceSizePublisher->request($segmentId)) {
                $queued++;
            }
        }

        $this->messageManager->addSuccessMessage(__(
            '%1 segment(s) queued for audience size recalculation, %2 skipped (already up to date or in progress).',
            $queued,
            count($segmentIds) - $queued
        ));

        return $this->resultRedirectFactory->create()->setPath('*/*/');
    }
}
