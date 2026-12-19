<?php
declare(strict_types=1);

namespace Ordo\Automation\Controller\Adminhtml\Segment;

use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\JsonFactory;
use Ordo\Automation\Model\Queue\SegmentAudienceSizePublisher;
use Ordo\Automation\Model\Segment\SegmentMemberStore;

/**
 * Backs the Segment Overlap page's (Controller\Adminhtml\Segment\Overlap) "Compare" button -
 * returns the two segments' sizes plus their intersection/unique-remainder counts, counted in the
 * database over the stored segment membership (Model\Segment\SegmentMemberStore) instead of
 * resolving both segments inside the request. The counts are as of each segment's last
 * audience-size recount. A segment with no stored membership yet (never counted, or saved since)
 * gets a recount queued and the admin is asked to try again shortly. See docs/adr/0117.
 */
class OverlapCompute extends AbstractSegmentAction implements HttpGetActionInterface
{
    public function __construct(
        Context $context,
        private readonly JsonFactory $resultJsonFactory,
        private readonly SegmentMemberStore $memberStore,
        private readonly SegmentAudienceSizePublisher $audienceSizePublisher
    ) {
        parent::__construct($context);
    }

    public function execute()
    {
        $result = $this->resultJsonFactory->create();

        $segmentIdA = (int) $this->getRequest()->getParam('segment_id_a');
        $segmentIdB = (int) $this->getRequest()->getParam('segment_id_b');

        if ($segmentIdA <= 0 || $segmentIdB <= 0 || $segmentIdA === $segmentIdB) {
            return $result->setData(['error' => (string) __('Pick two different segments.')]);
        }

        $notComputed = false;
        foreach ([$segmentIdA, $segmentIdB] as $segmentId) {
            if ($this->memberStore->getComputedAt($segmentId) === null) {
                $this->audienceSizePublisher->request($segmentId);
                $notComputed = true;
            }
        }

        if ($notComputed) {
            return $result->setData(['error' => (string) __(
                'The members of at least one of these segments have not been calculated yet.'
                . ' The calculation has been started - please compare again in a minute.'
            )]);
        }

        $sizeA = $this->memberStore->countMembers($segmentIdA);
        $sizeB = $this->memberStore->countMembers($segmentIdB);
        $intersection = $this->memberStore->countSharedMembers($segmentIdA, $segmentIdB);

        return $result->setData([
            'size_a' => $sizeA,
            'size_b' => $sizeB,
            'intersection' => $intersection,
            'unique_a' => $sizeA - $intersection,
            'unique_b' => $sizeB - $intersection,
        ]);
    }
}
