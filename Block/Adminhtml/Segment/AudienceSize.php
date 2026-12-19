<?php
declare(strict_types=1);

namespace Ordo\Automation\Block\Adminhtml\Segment;

use Magento\Backend\Block\Template\Context;
use Magento\Framework\Registry;
use Ordo\Automation\Model\Segment\AudienceSizeRecountState;

/**
 * "Estimated audience size" panel on the Segment Edit page. Shows the segment's stored count
 * (the same cached column the segment grid shows) and lets the admin queue a recount
 * (Controller\Adminhtml\Segment\AudienceSize), then polls AudienceSizeStatus until it is stored -
 * see view/adminhtml/web/js/segment-audience-size.js. The initial values come from the segment
 * the edit controller already loaded, so rendering the panel costs no extra query.
 */
class AudienceSize extends AbstractSegmentEditBlock
{
    /**
     * @param array<string, mixed> $data
     */
    public function __construct(
        Context $context,
        Registry $registry,
        private readonly AudienceSizeRecountState $recountState,
        array $data = []
    ) {
        parent::__construct($context, $registry, $data);
    }

    public function getAudienceSizeUrl(): string
    {
        return $this->getUrl('*/segment/audienceSize');
    }

    public function getAudienceSizeStatusUrl(): string
    {
        return $this->getUrl('*/segment/audienceSizeStatus');
    }

    /**
     * @return array{status: string, size: int|null, computed_at: string}
     */
    public function getStoredAudienceSize(): array
    {
        $segment = $this->getSegment();
        $size = $segment?->getData('estimated_audience_size');
        $status = $segment?->getData('audience_size_status');
        $requestedAt = $segment?->getData('audience_size_requested_at');
        $computedAt = $segment?->getData('audience_size_computed_at');

        return [
            'status' => $this->recountState->effectiveStatus(
                is_string($status) ? $status : '',
                is_string($requestedAt) ? $requestedAt : null
            ),
            'size' => is_numeric($size) ? (int) $size : null,
            'computed_at' => is_string($computedAt) ? $computedAt : '',
        ];
    }
}
