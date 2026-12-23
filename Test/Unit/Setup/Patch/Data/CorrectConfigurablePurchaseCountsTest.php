<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Setup\Patch\Data;

use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\FlagManager;
use Magento\Framework\Setup\ModuleDataSetupInterface;
use Ordo\Automation\Setup\Patch\Data\CorrectConfigurablePurchaseCounts;
use PHPUnit\Framework\TestCase;

class CorrectConfigurablePurchaseCountsTest extends TestCase
{
    public function testTheExtraLinesOfCountedOrdersAreTakenOff(): void
    {
        $where = [];
        $select = $this->createStub(Select::class);
        foreach (['from', 'joinInner', 'group'] as $method) {
            $select->method($method)->willReturnSelf();
        }
        $select->method('where')->willReturnCallback(
            function (string $condition, mixed $value = null) use (&$where, $select): Select {
                $where[$condition] = $value;

                return $select;
            }
        );
        $select->method('assemble')->willReturn('SELECT EXTRA');
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->method('quoteIdentifier')->willReturnArgument(0);
        $connection->expects(self::once())->method('query')->with(
            'UPDATE p_ordo_product_performance AS performance INNER JOIN (SELECT EXTRA) AS extra'
            . ' ON extra.sku = performance.sku'
            . ' SET performance.purchase_count = GREATEST(performance.purchase_count - extra.qty, 0)'
        );

        $patch = $this->patch($connection, 900);

        self::assertSame($patch, $patch->apply());
        self::assertSame(
            ['oi.product_type = ?' => 'configurable', 'o.state != ?' => 'canceled', 'o.entity_id <= ?' => 900],
            $where
        );
    }

    public function testNothingToCorrectBeforeTheFirstCount(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects(self::never())->method('query');

        $patch = $this->patch($connection, null);

        self::assertSame($patch, $patch->apply());
        self::assertSame([], CorrectConfigurablePurchaseCounts::getDependencies());
        self::assertSame([], $patch->getAliases());
    }

    private function patch(AdapterInterface $connection, ?int $watermark): CorrectConfigurablePurchaseCounts
    {
        $setup = $this->createStub(ModuleDataSetupInterface::class);
        $setup->method('getConnection')->willReturn($connection);
        $setup->method('getTable')->willReturnCallback(static fn (string $table): string => 'p_' . $table);
        $flagManager = $this->createStub(FlagManager::class);
        $flagManager->method('getFlagData')->willReturn($watermark);

        return new CorrectConfigurablePurchaseCounts($setup, $flagManager);
    }
}
