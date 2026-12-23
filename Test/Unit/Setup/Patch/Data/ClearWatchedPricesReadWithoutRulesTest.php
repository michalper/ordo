<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Setup\Patch\Data;

use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Setup\ModuleDataSetupInterface;
use Ordo\Automation\Setup\Patch\Data\ClearWatchedPricesReadWithoutRules;
use PHPUnit\Framework\TestCase;

class ClearWatchedPricesReadWithoutRulesTest extends TestCase
{
    public function testApplyClearsTheKnownPriceOfWaitingPriceDropWatches(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects(self::once())->method('update')->with(
            'pfx_ordo_price_watch_subscription',
            ['last_known_price' => null],
            ['watch_type = ?' => 'price_drop', 'notified_at IS NULL']
        );

        $moduleDataSetup = $this->createStub(ModuleDataSetupInterface::class);
        $moduleDataSetup->method('getConnection')->willReturn($connection);
        $moduleDataSetup->method('getTable')->willReturnCallback(fn (string $t): string => 'pfx_' . $t);

        $patch = new ClearWatchedPricesReadWithoutRules($moduleDataSetup);
        self::assertSame($patch, $patch->apply());
    }

    public function testGetDependenciesAndAliasesAreEmpty(): void
    {
        $patch = new ClearWatchedPricesReadWithoutRules($this->createStub(ModuleDataSetupInterface::class));

        self::assertSame([], ClearWatchedPricesReadWithoutRules::getDependencies());
        self::assertSame([], $patch->getAliases());
    }
}
