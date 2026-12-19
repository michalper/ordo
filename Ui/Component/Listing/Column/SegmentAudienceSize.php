<?php
declare(strict_types=1);

namespace Ordo\Automation\Ui\Component\Listing\Column;

use Magento\Framework\View\Element\UiComponent\ContextInterface;
use Magento\Framework\View\Element\UiComponentFactory;
use Magento\Ui\Component\Listing\Columns\Column;
use Ordo\Automation\Model\Segment\AudienceSizeRecountState;

/**
 * Segment grid "Estimated Audience Size": the stored count, marked "(recalculating...)" while a
 * recount is queued or running (Model\Segment\AudienceSizeRecountState). Reads only the row the
 * grid already loaded - no extra query, and no polling on the grid.
 */
class SegmentAudienceSize extends Column
{
    /**
     * @param array<string, mixed> $components
     * @param array<string, mixed> $data
     */
    public function __construct(
        ContextInterface $context,
        UiComponentFactory $uiComponentFactory,
        private readonly AudienceSizeRecountState $recountState,
        array $components = [],
        array $data = []
    ) {
        parent::__construct($context, $uiComponentFactory, $components, $data);
    }

    /**
     * @param array<string, mixed> $dataSource
     * @return array<string, mixed>
     */
    public function prepareDataSource(array $dataSource)
    {
        $data = $dataSource['data'] ?? null;
        $items = is_array($data) ? ($data['items'] ?? null) : null;
        if (!is_array($data) || !is_array($items)) {
            return $dataSource;
        }

        $fieldName = $this->getData('name');
        $fieldName = is_string($fieldName) ? $fieldName : '';

        foreach ($items as $index => $item) {
            if (!is_array($item) || !$this->isRecountInProgress($item)) {
                continue;
            }

            $value = $item[$fieldName] ?? null;
            $item[$fieldName] = trim((is_scalar($value) ? (string) $value : '') . ' ' . __('(recalculating...)'));
            $items[$index] = $item;
        }

        $data['items'] = $items;
        $dataSource['data'] = $data;

        return $dataSource;
    }

    /**
     * @param array<mixed> $item
     */
    private function isRecountInProgress(array $item): bool
    {
        $status = $item['audience_size_status'] ?? null;
        $requestedAt = $item['audience_size_requested_at'] ?? null;

        return $this->recountState->effectiveStatus(
            is_string($status) ? $status : '',
            is_string($requestedAt) ? $requestedAt : null
        ) !== AudienceSizeRecountState::STATUS_IDLE;
    }
}
