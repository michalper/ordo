<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Setup\Patch\Data;

use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Setup\ModuleDataSetupInterface;
use Ordo\Automation\Setup\Patch\Data\AddPendingApprovalOrderStatus;
use Ordo\Automation\Setup\Patch\Data\ShowPendingApprovalOrdersToCustomers;
use PHPUnit\Framework\TestCase;

class ShowPendingApprovalOrdersToCustomersTest extends TestCase
{
    public function testMarksOnlyTheApprovalStatusAsVisible(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects(self::once())->method('update')->with(
            'p_sales_order_status_state',
            ['visible_on_front' => 1],
            ['status = ?' => 'ordo_pending_approval']
        );
        $setup = $this->createStub(ModuleDataSetupInterface::class);
        $setup->method('getConnection')->willReturn($connection);
        $setup->method('getTable')->willReturnCallback(static fn (string $table): string => 'p_' . $table);

        $patch = new ShowPendingApprovalOrdersToCustomers($setup);

        self::assertSame($patch, $patch->apply());
        self::assertSame([], $patch->getAliases());
        // The status has to exist first.
        self::assertSame([AddPendingApprovalOrderStatus::class], $patch::getDependencies());
    }
}
