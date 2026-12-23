<?php
declare(strict_types=1);

namespace Ordo\Automation\Ui\Component\Listing\Column;

use Magento\Framework\Pricing\Helper\Data as PricingHelper;
use Magento\Framework\View\Element\UiComponent\ContextInterface;
use Magento\Framework\View\Element\UiComponentFactory;
use Magento\Ui\Component\Listing\Columns\Column;

/**
 * An amount kept in the base currency, shown as money ("$1,234.50") instead of the raw database
 * value ("1234.5000"). An empty value stays empty: it means "not known yet", not zero.
 */
class BaseCurrencyAmount extends Column
{
    /**
     * @param array<string, mixed> $components
     * @param array<string, mixed> $data
     */
    public function __construct(
        ContextInterface $context,
        UiComponentFactory $uiComponentFactory,
        private readonly PricingHelper $pricingHelper,
        array $components = [],
        array $data = []
    ) {
        parent::__construct($context, $uiComponentFactory, $components, $data);
    }

    /**
     * @param array{data?: array{items?: array<int, array<string, mixed>>}} $dataSource
     * @return array<string, mixed>
     */
    public function prepareDataSource(array $dataSource): array
    {
        $name = $this->getData('name');
        $fieldName = is_string($name) ? $name : '';
        foreach ($dataSource['data']['items'] ?? [] as $key => $item) {
            $amount = $item[$fieldName] ?? null;
            if (is_numeric($amount)) {
                $item[$fieldName] = (string) $this->pricingHelper->currency((float) $amount, true, false);
                $dataSource['data']['items'][$key] = $item;
            }
        }

        return $dataSource;
    }
}
