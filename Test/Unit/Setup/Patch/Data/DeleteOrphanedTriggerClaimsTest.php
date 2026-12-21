<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Setup\Patch\Data;

use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Setup\ModuleDataSetupInterface;
use Ordo\Automation\Setup\Patch\Data\DeleteOrphanedTriggerClaims;
use PHPUnit\Framework\TestCase;

class DeleteOrphanedTriggerClaimsTest extends TestCase
{
    public function testApplyDeletesClaimsOfDeletedCampaignsFromEachClaimTable(): void
    {
        $fromTables = [];
        $select = $this->createMock(Select::class);
        $select->expects(self::exactly(3))->method('from')
            ->willReturnCallback(function (array $name, array $cols) use (&$fromTables, $select): Select {
                self::assertSame([], $cols);
                $fromTables[] = $name;

                return $select;
            });
        $select->expects(self::exactly(3))->method('joinLeft')
            ->with(['c' => 'pfx_ordo_campaign'], 'c.entity_id = claim.campaign_id', [])->willReturnSelf();
        $select->expects(self::exactly(3))->method('where')->with('c.entity_id IS NULL')->willReturnSelf();

        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->expects(self::exactly(3))->method('deleteFromSelect')->with($select, 'claim')
            ->willReturn('DELETE SQL');
        $connection->expects(self::exactly(3))->method('query')->with('DELETE SQL');

        $moduleDataSetup = $this->createStub(ModuleDataSetupInterface::class);
        $moduleDataSetup->method('getConnection')->willReturn($connection);
        $moduleDataSetup->method('getTable')->willReturnCallback(fn (string $t): string => 'pfx_' . $t);

        $patch = new DeleteOrphanedTriggerClaims($moduleDataSetup);
        self::assertSame($patch, $patch->apply());
        self::assertSame([
            ['claim' => 'pfx_ordo_customer_inactive_trigger_claim'],
            ['claim' => 'pfx_ordo_customer_anniversary_trigger_claim'],
            ['claim' => 'pfx_ordo_segment_blast_trigger_claim'],
        ], $fromTables);
    }

    public function testGetDependenciesAndAliasesAreEmpty(): void
    {
        $patch = new DeleteOrphanedTriggerClaims($this->createStub(ModuleDataSetupInterface::class));

        self::assertSame([], DeleteOrphanedTriggerClaims::getDependencies());
        self::assertSame([], $patch->getAliases());
    }
}
