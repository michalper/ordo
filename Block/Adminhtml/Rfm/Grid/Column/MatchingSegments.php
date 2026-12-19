<?php
declare(strict_types=1);

namespace Ordo\Automation\Block\Adminhtml\Rfm\Grid\Column;

use Magento\Framework\View\Element\UiComponent\ContextInterface;
use Magento\Framework\View\Element\UiComponentFactory;
use Magento\Ui\Component\Listing\Columns\Column;
use Ordo\Automation\Model\Segment\SegmentMemberStore;

/**
 * Answers the one thing the RFM report didn't (ROADMAP.md "Admin UX" Phase 2): given this
 * customer's current RFM standing, which of this merchant's own saved segments would they
 * qualify for right now — turning a report that ended at a number into one that leads directly
 * into an action ("go run/adjust the campaign tied to that segment"), instead of requiring a
 * merchant to cross-reference this grid against the Segments screen by hand.
 *
 * Reads the stored segment membership (Model\Segment\SegmentMemberStore) for just the customers
 * on the current page - one indexed query - instead of resolving every enabled segment against
 * the whole customer base inside the grid request, which took several seconds per load on a large
 * store. The names are as fresh as each segment's last audience-size recount (hourly, or an
 * admin's Refresh on the segment page); a segment saved since then is left out until it is recounted.
 * See docs/adr/0117.
 */
class MatchingSegments extends Column
{
    /**
     * @param array<int, mixed> $components
     * @param array<string, mixed> $data
     */
    public function __construct(
        ContextInterface $context,
        UiComponentFactory $uiComponentFactory,
        private readonly SegmentMemberStore $memberStore,
        array $components = [],
        array $data = []
    ) {
        parent::__construct($context, $uiComponentFactory, $components, $data);
    }

    /**
     * @param array<string, mixed> $dataSource
     * @return array<string, mixed>
     */
    public function prepareDataSource(array $dataSource): array
    {
        /** @var array<string, mixed> $dataSource parent's own signature has no generics */
        $dataSource = parent::prepareDataSource($dataSource);

        $sourceData = $dataSource['data'] ?? null;
        $items = is_array($sourceData) ? ($sourceData['items'] ?? null) : null;

        if (!is_array($sourceData) || !is_array($items) || $items === []) {
            return $dataSource;
        }

        $nameData = $this->getData('name');
        $fieldName = is_string($nameData) ? $nameData : 'matching_segments';

        $customerIds = [];
        foreach ($items as $item) {
            $rawCustomerId = is_array($item) ? ($item['entity_id'] ?? null) : null;
            if (is_numeric($rawCustomerId)) {
                $customerIds[] = (int) $rawCustomerId;
            }
        }
        $segmentNamesByCustomerId = $this->memberStore->fetchEnabledSegmentNamesByCustomer($customerIds);

        foreach ($items as &$item) {
            if (!is_array($item)) {
                continue;
            }

            $rawCustomerId = $item['entity_id'] ?? null;
            $customerId = is_numeric($rawCustomerId) ? (int) $rawCustomerId : 0;
            $matchingNames = $segmentNamesByCustomerId[$customerId] ?? [];
            $item[$fieldName] = implode(', ', $matchingNames);
        }
        unset($item);

        $sourceData['items'] = $items;
        $dataSource['data'] = $sourceData;

        return $dataSource;
    }
}
