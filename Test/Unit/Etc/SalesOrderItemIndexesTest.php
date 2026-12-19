<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Etc;

use PHPUnit\Framework\TestCase;

/**
 * The purchased-SKU and purchased-category segment conditions look order lines up by sku and
 * product_id, which Magento_Sales does not index (docs/adr/0112). The module adds both indexes to
 * that core table - and must add nothing else: no column, and no comment or engine that would
 * overwrite the core declaration.
 */
class SalesOrderItemIndexesTest extends TestCase
{
    public function testDeclaresOnlyTheSkuAndProductIdIndexesOnSalesOrderItem(): void
    {
        $schema = simplexml_load_file(__DIR__ . '/../../../etc/db_schema.xml');
        self::assertNotFalse($schema);

        $tables = $schema->xpath('/schema/table[@name="sales_order_item"]');
        self::assertIsArray($tables);
        self::assertCount(1, $tables);
        $table = $tables[0];

        self::assertSame('sales', (string) $table['resource']);
        self::assertSame('', (string) $table['comment']);
        self::assertSame('', (string) $table['engine']);
        self::assertCount(0, $table->column);
        self::assertCount(0, $table->constraint);

        $indexes = [];
        foreach ($table->index as $index) {
            self::assertSame('btree', (string) $index['indexType']);
            $columns = [];
            foreach ($index->column as $column) {
                $columns[] = (string) $column['name'];
            }
            $indexes[(string) $index['referenceId']] = $columns;
        }
        self::assertSame(
            ['SALES_ORDER_ITEM_SKU' => ['sku'], 'SALES_ORDER_ITEM_PRODUCT_ID' => ['product_id']],
            $indexes
        );
    }

    public function testWhitelistListsBothIndexes(): void
    {
        $whitelist = json_decode(
            (string) file_get_contents(__DIR__ . '/../../../etc/db_schema_whitelist.json'),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        self::assertSame(
            ['index' => ['SALES_ORDER_ITEM_SKU' => true, 'SALES_ORDER_ITEM_PRODUCT_ID' => true]],
            $whitelist['sales_order_item']
        );
    }
}
