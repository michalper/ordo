<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Etc;

use PHPUnit\Framework\TestCase;

/**
 * Ordo's per-customer order lookups (last order for inactive customers, first order for
 * anniversaries and CLV, "ordered since" for the abandonment crons) filter sales_order by
 * customer_id, mostly state != canceled, and read created_at. The module adds one index for
 * them to that core table (docs/adr/0125) - and must add nothing else: no column, and no
 * comment or engine that would overwrite the core declaration.
 */
class SalesOrderCustomerIndexTest extends TestCase
{
    public function testDeclaresOnlyTheCustomerStateCreatedIndexOnSalesOrder(): void
    {
        $schema = simplexml_load_file(__DIR__ . '/../../../etc/db_schema.xml');
        self::assertNotFalse($schema);

        $tables = $schema->xpath('/schema/table[@name="sales_order"]');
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
            ['SALES_ORDER_CUSTOMER_ID_STATE_CREATED_AT' => ['customer_id', 'state', 'created_at']],
            $indexes
        );
    }

    public function testWhitelistListsTheIndex(): void
    {
        $whitelist = json_decode(
            (string) file_get_contents(__DIR__ . '/../../../etc/db_schema_whitelist.json'),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        self::assertSame(
            ['index' => ['SALES_ORDER_CUSTOMER_ID_STATE_CREATED_AT' => true]],
            $whitelist['sales_order']
        );
    }
}
