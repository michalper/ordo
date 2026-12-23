<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Setup\Patch\Data;

use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Setup\ModuleDataSetupInterface;
use Ordo\Automation\Setup\Patch\Data\DeleteAttributionOfCanceledOrders;
use PHPUnit\Framework\TestCase;

class DeleteAttributionOfCanceledOrdersTest extends TestCase
{
    public function testApplyDeletesTheAttributionOfCanceledOrders(): void
    {
        $select = $this->createMock(Select::class);
        $select->expects(self::once())->method('from')
            ->with(['ca' => 'pfx_ordo_campaign_attribution'], [])->willReturnSelf();
        $select->expects(self::once())->method('joinInner')
            ->with(['so' => 'pfx_sales_order'], 'so.entity_id = ca.order_id', [])->willReturnSelf();
        $select->expects(self::once())->method('where')->with('so.state = ?', 'canceled')->willReturnSelf();

        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->expects(self::once())->method('deleteFromSelect')->with($select, 'ca')->willReturn('DELETE SQL');
        $connection->expects(self::once())->method('query')->with('DELETE SQL');

        $moduleDataSetup = $this->createStub(ModuleDataSetupInterface::class);
        $moduleDataSetup->method('getConnection')->willReturn($connection);
        $moduleDataSetup->method('getTable')->willReturnCallback(fn (string $t): string => 'pfx_' . $t);

        $patch = new DeleteAttributionOfCanceledOrders($moduleDataSetup);
        self::assertSame($patch, $patch->apply());
    }

    public function testGetDependenciesAndAliasesAreEmpty(): void
    {
        $patch = new DeleteAttributionOfCanceledOrders($this->createStub(ModuleDataSetupInterface::class));

        self::assertSame([], DeleteAttributionOfCanceledOrders::getDependencies());
        self::assertSame([], $patch->getAliases());
    }
}
