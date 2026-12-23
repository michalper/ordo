<?php
declare(strict_types=1);

namespace Ordo\Automation\Ui\Component\Listing\Column;

use Magento\Framework\View\Element\UiComponent\ContextInterface;
use Magento\Framework\View\Element\UiComponentFactory;
use Magento\Ui\Component\Listing\Columns\Column;
use Ordo\Automation\Model\Campaign\TypeMenu;

/**
 * Campaign grid "Triggers": the names used in the flow editor instead of the stored codes.
 */
class CampaignTriggers extends Column
{
    /**
     * @param array<string, mixed> $components
     * @param array<string, mixed> $data
     */
    public function __construct(
        ContextInterface $context,
        UiComponentFactory $uiComponentFactory,
        private readonly TypeMenu $typeMenu,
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

        $labels = $this->typeMenu->getTriggerLabels();
        foreach ($items as $index => $item) {
            $codes = is_array($item) ? ($item['triggers'] ?? null) : null;
            if (!is_array($item) || !is_string($codes)) {
                continue;
            }

            $item['triggers'] = implode(', ', array_map(
                static fn (string $code): string => $labels[$code] ?? $code,
                explode(', ', $codes)
            ));
            $items[$index] = $item;
        }

        $data['items'] = $items;
        $dataSource['data'] = $data;

        return $dataSource;
    }
}
