<?php
declare(strict_types=1);

namespace Ordo\Automation\Controller\Adminhtml\Segment;

use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Exception\LocalizedException;
use Ordo\Automation\Model\Queue\SegmentBulkActionPublisher;
use Ordo\Automation\Model\ResourceModel\Segment as SegmentResource;
use Ordo\Automation\Model\Segment\BulkActionMenu;
use Ordo\Automation\Model\SegmentFactory;

/**
 * Validates the requested bulk action and queues it for the segment - nothing more in the
 * request. Who is in the segment is resolved by SegmentBulkActionConsumer when the job starts
 * (resolving a big segment takes seconds to minutes, which does not belong in a request), so the
 * confirmation can only quote the segment's last counted audience size. See docs/adr/0117.
 */
class BulkAction extends AbstractSegmentAction implements HttpPostActionInterface
{
    public function __construct(
        Context $context,
        private readonly SegmentFactory $segmentFactory,
        private readonly SegmentResource $segmentResource,
        private readonly SegmentBulkActionPublisher $segmentBulkActionPublisher,
        private readonly BulkActionMenu $bulkActionMenu
    ) {
        parent::__construct($context);
    }

    public function execute()
    {
        $segmentId = (int) $this->getRequest()->getParam('segment_id');
        $actionType = (string) $this->getRequest()->getParam('action_type');
        $resultRedirect = $this->resultRedirectFactory->create();
        $resultRedirect->setPath('*/*/edit', ['entity_id' => $segmentId]);

        try {
            $lastCountedSize = $this->getLastCountedSize($segmentId);
            $label = $this->bulkActionMenu->getLabel($actionType)
                ?? throw new LocalizedException(__('Invalid bulk action type.'));
            $params = $this->buildParams($actionType);

            $this->segmentBulkActionPublisher->publishForSegment($segmentId, $actionType, $params);

            $this->messageManager->addSuccessMessage($lastCountedSize === null
                ? __('Queued "%1" for everyone in this segment. It runs in the background.', $label)
                : __(
                    'Queued "%1" for everyone in this segment (%2 customer(s) at the last count).'
                    . ' It runs in the background.',
                    $label,
                    $lastCountedSize
                ));
        } catch (LocalizedException $e) {
            $this->messageManager->addErrorMessage($e->getMessage());
        }

        return $resultRedirect;
    }

    /**
     * @return int|null null if the segment was never counted
     */
    private function getLastCountedSize(int $segmentId): ?int
    {
        if ($segmentId <= 0) {
            throw new LocalizedException(__('Invalid segment.'));
        }

        $segment = $this->segmentFactory->create();
        $this->segmentResource->load($segment, $segmentId);

        if (!$segment->getEntityId()) {
            throw new LocalizedException(__('This segment no longer exists.'));
        }

        $size = $segment->getData('estimated_audience_size');

        return is_numeric($size) ? (int) $size : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildParams(string $actionType): array
    {
        return match ($actionType) {
            'add_tag', 'remove_tag' => ['tags' => [$this->getTag()]],
            // Points of the score can be taken away; loyalty points can only be given.
            'add_points' => ['points' => $this->getPoints(PHP_INT_MIN)],
            'add_loyalty_points' => ['points' => $this->getPoints(1)],
            'change_customer_group' => ['group_id' => $this->getCustomerGroupId()],
            default => [],
        };
    }

    private function getCustomerGroupId(): int
    {
        $groupId = filter_var($this->getRequest()->getParam('group_id'), FILTER_VALIDATE_INT);

        if ($groupId === false || !isset($this->bulkActionMenu->getCustomerGroups()[$groupId])) {
            throw new LocalizedException(__('Please choose a customer group.'));
        }

        return $groupId;
    }

    private function getTag(): string
    {
        $tag = $this->getRequest()->getParam('tag');
        $tag = is_string($tag) ? trim($tag) : '';

        if ($tag === '') {
            throw new LocalizedException(__('Please enter a tag.'));
        }

        return $tag;
    }

    private function getPoints(int $minimum): int
    {
        $points = filter_var($this->getRequest()->getParam('points'), FILTER_VALIDATE_INT);

        if ($points === false || $points === 0 || $points < $minimum) {
            throw new LocalizedException(__('Please enter a valid number of points.'));
        }

        return $points;
    }
}
