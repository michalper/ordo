<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Setup\Patch\Data;

use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Setup\ModuleDataSetupInterface;
use Ordo\Automation\Setup\Patch\Data\DeleteOrphanedQuoteGiftItems;
use PHPUnit\Framework\TestCase;

class DeleteOrphanedQuoteGiftItemsTest extends TestCase
{
    public function testApplyDeletesGiftRowsWhoseCartLineIsGone(): void
    {
        $select = $this->createMock(Select::class);
        $select->expects(self::once())->method('from')
            ->with(['gi' => 'pfx_ordo_quote_gift_item'], [])->willReturnSelf();
        $select->expects(self::once())->method('joinLeft')
            ->with(['qi' => 'pfx_quote_item'], 'qi.item_id = gi.quote_item_id', [])->willReturnSelf();
        $select->expects(self::once())->method('where')->with('qi.item_id IS NULL')->willReturnSelf();

        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->expects(self::once())->method('deleteFromSelect')->with($select, 'gi')->willReturn('DELETE SQL');
        $connection->expects(self::once())->method('query')->with('DELETE SQL');

        $moduleDataSetup = $this->createStub(ModuleDataSetupInterface::class);
        $moduleDataSetup->method('getConnection')->willReturn($connection);
        $moduleDataSetup->method('getTable')->willReturnCallback(fn (string $t): string => 'pfx_' . $t);

        $patch = new DeleteOrphanedQuoteGiftItems($moduleDataSetup);
        self::assertSame($patch, $patch->apply());
    }

    public function testGetDependenciesAndAliasesAreEmpty(): void
    {
        $patch = new DeleteOrphanedQuoteGiftItems($this->createStub(ModuleDataSetupInterface::class));

        self::assertSame([], DeleteOrphanedQuoteGiftItems::getDependencies());
        self::assertSame([], $patch->getAliases());
    }
}
