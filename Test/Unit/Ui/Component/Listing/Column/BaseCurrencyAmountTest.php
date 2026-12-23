<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Ui\Component\Listing\Column;

use Magento\Framework\Pricing\Helper\Data as PricingHelper;
use Magento\Framework\View\Element\UiComponent\ContextInterface;
use Magento\Framework\View\Element\UiComponent\Processor;
use Magento\Framework\View\Element\UiComponentFactory;
use Ordo\Automation\Ui\Component\Listing\Column\BaseCurrencyAmount;
use PHPUnit\Framework\TestCase;

class BaseCurrencyAmountTest extends TestCase
{
    public function testShowsAmountsAsMoneyAndLeavesEmptyOnesEmpty(): void
    {
        $context = $this->createStub(ContextInterface::class);
        $context->method('getProcessor')->willReturn($this->createStub(Processor::class));
        $pricingHelper = $this->createMock(PricingHelper::class);
        $pricingHelper->expects(self::exactly(2))->method('currency')->willReturnMap([
            [1234.5, true, false, '$1,234.50'],
            [0.0, true, false, '$0.00'],
        ]);

        $column = new BaseCurrencyAmount(
            $context,
            $this->createStub(UiComponentFactory::class),
            $pricingHelper,
            [],
            ['name' => 'revenue']
        );

        self::assertSame([], $column->prepareDataSource([]));

        $result = $column->prepareDataSource(['data' => ['items' => [
            ['entity_id' => 1, 'revenue' => '1234.5000'],
            ['entity_id' => 2, 'revenue' => '0.0000'],
            ['entity_id' => 3, 'revenue' => null],
            ['entity_id' => 4],
        ]]]);

        self::assertSame([
            ['entity_id' => 1, 'revenue' => '$1,234.50'],
            ['entity_id' => 2, 'revenue' => '$0.00'],
            ['entity_id' => 3, 'revenue' => null],
            ['entity_id' => 4],
        ], $result['data']['items']);
    }
}
