<?php
declare(strict_types=1);

namespace Ordo\Automation\Block\Adminhtml\Segment;

use Magento\Backend\Block\Template\Context;
use Magento\Framework\Registry;
use Ordo\Automation\Model\Segment\AudienceSizeRecountState;
use Ordo\Automation\Plugin\Customer\SegmentGridFilterPlugin;

/**
 * "How many customers" line at the top of the segment form: the stored count (the same column the
 * segment grid shows), "Count customers", which also counts conditions that aren't saved yet, and a
 * link to the list of customers - see view/adminhtml/web/js/segment-audience-size.js. The initial
 * values come from the segment the edit controller already loaded, so it costs no extra query.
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
     * Magento's customer grid with this segment chosen in its filters
     * (view/adminhtml/ui_component/customer_listing.xml).
     */
    public function getCustomersUrl(): string
    {
        return $this->getUrl('customer/index/index', [
            '_query' => ['filters' => [SegmentGridFilterPlugin::FILTER => $this->getSegmentId()]],
        ]);
    }

    public function canShowCustomers(): bool
    {
        return $this->isSegmentSaved() && $this->_authorization->isAllowed('Magento_Customer::manage');
    }

    /**
     * What segment-audience-size.js shows. %1 is filled in by the script.
     */
    public function getTextsJson(): string
    {
        return (string) json_encode([
            'size' => __('Matching customers: %1'),
            'notCounted' => __('Not counted yet'),
            'counting' => __('Counting…'),
            'failed' => __('Could not count the customers. Try again.'),
            'stillCounting' => __('Still counting. Come back in a few minutes.'),
            'countedAt' => __('Counted %1'),
            'changedHint' => __('You changed the conditions. Count again to see how many customers match now.'),
            'previewHint' => __('With your unsaved changes. Save the segment to see the list of customers.'),
        ]);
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
