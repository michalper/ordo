<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Setup\Patch\Data;

use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Setup\ModuleDataSetupInterface;
use Ordo\Automation\Setup\Patch\Data\FillOfferReminderExpiryDates;
use PHPUnit\Framework\TestCase;

class FillOfferReminderExpiryDatesTest extends TestCase
{
    public function testApplyGivesOldRemindersTheirOffersCurrentExpiryDate(): void
    {
        $select = $this->createMock(Select::class);
        $select->expects(self::once())->method('join')
            ->with(['o' => 'pfx_ordo_offer'], 'o.entity_id = l.offer_id', ['expires_at' => 'o.expires_at'])
            ->willReturnSelf();
        $select->expects(self::once())->method('where')->with('l.expires_at IS NULL')->willReturnSelf();

        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->expects(self::once())->method('updateFromSelect')
            ->with($select, ['l' => 'pfx_ordo_offer_reminder_log'])->willReturn('UPDATE SQL');
        $connection->expects(self::once())->method('query')->with('UPDATE SQL');

        $moduleDataSetup = $this->createStub(ModuleDataSetupInterface::class);
        $moduleDataSetup->method('getConnection')->willReturn($connection);
        $moduleDataSetup->method('getTable')->willReturnCallback(fn (string $t): string => 'pfx_' . $t);

        $patch = new FillOfferReminderExpiryDates($moduleDataSetup);
        self::assertSame($patch, $patch->apply());
    }

    public function testGetDependenciesAndAliasesAreEmpty(): void
    {
        $patch = new FillOfferReminderExpiryDates($this->createStub(ModuleDataSetupInterface::class));

        self::assertSame([], FillOfferReminderExpiryDates::getDependencies());
        self::assertSame([], $patch->getAliases());
    }
}
