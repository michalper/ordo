<?php
declare(strict_types=1);

namespace Ordo\Automation\Block\Adminhtml\Segment;

use Magento\Backend\Block\Template\Context;
use Magento\Framework\Registry;
use Ordo\Automation\Model\Segment\BulkActionMenu;

/**
 * "Bulk actions on current members" on the segment page: runs one action for everyone in the segment
 * through the BulkAction controller. A plain form; segment-bulk-actions.js shows the menu of actions.
 */
class BulkActions extends AbstractSegmentEditBlock
{
    /**
     * @param array<string, mixed> $data
     */
    public function __construct(
        Context $context,
        Registry $registry,
        private readonly BulkActionMenu $bulkActionMenu,
        array $data = []
    ) {
        parent::__construct($context, $registry, $data);
    }

    public function getFormAction(): string
    {
        return $this->getUrl('*/segment/bulkAction');
    }

    /**
     * @return array<int|string, string> group id => name
     */
    public function getCustomerGroups(): array
    {
        return $this->bulkActionMenu->getCustomerGroups();
    }

    /**
     * What segment-bulk-actions.js needs: the menu and its texts.
     */
    public function getConfigJson(): string
    {
        $size = $this->getSegment()?->getData('estimated_audience_size');

        return (string) json_encode([
            'menu' => $this->bulkActionMenu->getGroups(),
            'texts' => [
                'title' => __('Choose an action'),
                'chooseAnother' => __('Choose another'),
                'search' => __('Search'),
                'close' => __('Close'),
                'nothingFound' => __('Nothing found.'),
                'confirm' => is_numeric($size)
                    ? __('Run this for everyone in the segment? Customers at the last count: %1.', (int) $size)
                    : __('Run this for everyone in the segment?'),
            ],
        ]);
    }
}
