<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Ui\Component\Listing\Column;

use Magento\Framework\View\Element\UiComponent\ContextInterface;
use Magento\Framework\View\Element\UiComponent\Processor;
use Magento\Framework\View\Element\UiComponentFactory;
use Ordo\Automation\Model\Campaign\TypeMenu;
use Ordo\Automation\Ui\Component\Listing\Column\CampaignTriggers;
use PHPUnit\Framework\TestCase;

class CampaignTriggersTest extends TestCase
{
    public function testReturnsTheDataSourceUnchangedWithoutItems(): void
    {
        $dataSource = ['data' => ['totalRecords' => 0]];

        self::assertSame($dataSource, $this->makeColumn()->prepareDataSource($dataSource));
    }

    public function testShowsNamesAndKeepsCodesItDoesNotKnow(): void
    {
        $result = $this->makeColumn()->prepareDataSource(['data' => ['totalRecords' => 4, 'items' => [
            ['entity_id' => 1, 'triggers' => null],
            ['entity_id' => 2, 'triggers' => 'order_placed'],
            ['entity_id' => 3, 'triggers' => 'order_placed, from_another_module, tag_added'],
            ['entity_id' => 4],
        ]]]);

        self::assertSame(['data' => ['totalRecords' => 4, 'items' => [
            ['entity_id' => 1, 'triggers' => null],
            ['entity_id' => 2, 'triggers' => 'Order Placed'],
            ['entity_id' => 3, 'triggers' => 'Order Placed, from_another_module, Tag Added'],
            ['entity_id' => 4],
        ]]], $result);
    }

    private function makeColumn(): CampaignTriggers
    {
        $context = $this->createStub(ContextInterface::class);
        $context->method('getProcessor')->willReturn($this->createStub(Processor::class));
        $menu = $this->createStub(TypeMenu::class);
        $menu->method('getTriggerLabels')->willReturn(['order_placed' => 'Order Placed', 'tag_added' => 'Tag Added']);

        return new CampaignTriggers($context, $this->createStub(UiComponentFactory::class), $menu);
    }
}
