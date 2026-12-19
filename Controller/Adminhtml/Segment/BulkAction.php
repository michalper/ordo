<?php
declare(strict_types=1);

namespace Ordo\Automation\Controller\Adminhtml\Segment;

use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Exception\LocalizedException;
use Ordo\Automation\Model\Queue\SegmentBulkActionConsumer;
use Ordo\Automation\Model\Queue\SegmentBulkActionPublisher;
use Ordo\Automation\Model\ResourceModel\Segment as SegmentResource;
use Ordo\Automation\Model\SegmentFactory;

/**
 * Validates the requested bulk action and queues it for the segment - nothing more in the
 * request. Who is in the segment is resolved by SegmentBulkActionConsumer when the job starts
 * (resolving a big segment takes seconds to minutes, which does not belong in a request), so the
 * confirmation can only quote the segment's last counted audience size. See docs/adr/0117.
 */
class BulkAction extends AbstractSegmentAction implements HttpPostActionInterface
{
    private const array ACTION_LABELS = [
        SegmentBulkActionConsumer::ACTION_ADD_TAG => 'Add Tag',
        SegmentBulkActionConsumer::ACTION_ADD_POINTS => 'Add Points',
    ];

    public function __construct(
        Context $context,
        private readonly SegmentFactory $segmentFactory,
        private readonly SegmentResource $segmentResource,
        private readonly SegmentBulkActionPublisher $segmentBulkActionPublisher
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
            [$params, $lastCountedSize] = $this->validateAndBuildParams($segmentId, $actionType);

            $this->segmentBulkActionPublisher->publishForSegment($segmentId, $actionType, $params);

            $label = self::ACTION_LABELS[$actionType] ?? $actionType;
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
     * @return array{0: array<string, mixed>, 1: int|null} the action params and the segment's
     *   last counted audience size (null if never counted)
     */
    private function validateAndBuildParams(int $segmentId, string $actionType): array
    {
        if ($segmentId <= 0) {
            throw new LocalizedException(__('Invalid segment.'));
        }

        $segment = $this->segmentFactory->create();
        $this->segmentResource->load($segment, $segmentId);

        if (!$segment->getEntityId()) {
            throw new LocalizedException(__('This segment no longer exists.'));
        }

        if (!isset(self::ACTION_LABELS[$actionType])) {
            throw new LocalizedException(__('Invalid bulk action type.'));
        }

        $rawSize = $segment->getData('estimated_audience_size');
        $lastCountedSize = is_numeric($rawSize) ? (int) $rawSize : null;

        if ($actionType === SegmentBulkActionConsumer::ACTION_ADD_TAG) {
            $tag = trim((string) $this->getRequest()->getParam('tag'));

            if ($tag === '') {
                throw new LocalizedException(__('Please enter a tag.'));
            }

            return [['tags' => [$tag]], $lastCountedSize];
        }

        $points = $this->getRequest()->getParam('points');

        if ($points === null || $points === '' || !is_numeric($points)) {
            throw new LocalizedException(__('Please enter a valid number of points.'));
        }

        return [['points' => (int) $points], $lastCountedSize];
    }
}
