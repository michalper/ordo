<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Etc;

use PHPUnit\Framework\TestCase;

/**
 * The price-drop and back-in-stock scans read the next batch of unnotified watches of one type in
 * last_scanned_at order every 15 minutes. Without an index on exactly those columns, in that order,
 * every scan reads and sorts the whole subscription table.
 */
class PriceWatchScanIndexTest extends TestCase
{
    public function testDeclaresTheScanIndexInFilterThenSortOrder(): void
    {
        $schema = simplexml_load_file(__DIR__ . '/../../../etc/db_schema.xml');
        self::assertNotFalse($schema);

        $indexes = $schema->xpath(
            '/schema/table[@name="ordo_price_watch_subscription"]'
            . '/index[@referenceId="ORDO_PRICE_WATCH_SUBSCRIPTION_WATCH_TYPE_NOTIFIED_AT_LAST_SCANNED_AT_PRODUCT_ID"]'
        );
        self::assertIsArray($indexes);
        self::assertCount(1, $indexes);

        $columns = [];
        foreach ($indexes[0]->column as $column) {
            $columns[] = (string) $column['name'];
        }
        self::assertSame('btree', (string) $indexes[0]['indexType']);
        self::assertSame(['watch_type', 'notified_at', 'last_scanned_at', 'product_id'], $columns);
    }

    public function testWhitelistListsTheScanIndexUnderItsGeneratedName(): void
    {
        $whitelist = json_decode(
            (string) file_get_contents(__DIR__ . '/../../../etc/db_schema_whitelist.json'),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        $indexes = $whitelist['ordo_price_watch_subscription']['index'];
        self::assertTrue($indexes['IDX_8B21D0D3700D74E85B1E12DA019E60FE']);
        // The index it replaced stays listed, or an upgrade would not be allowed to drop it.
        self::assertTrue($indexes['IDX_5791C2E3E41951076FDD2469DB95A968']);
    }
}
