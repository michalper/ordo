<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Etc;

use PHPUnit\Framework\TestCase;

/**
 * A customer data export or erase request reads and deletes ordo_review_request_log rows by
 * customer_id. The table holds one row per completed order, so without an index on customer_id
 * each request reads the whole table.
 */
class ReviewRequestLogCustomerIndexTest extends TestCase
{
    public function testDeclaresTheCustomerIdIndex(): void
    {
        $schema = simplexml_load_file(__DIR__ . '/../../../etc/db_schema.xml');
        self::assertNotFalse($schema);

        $indexes = $schema->xpath(
            '/schema/table[@name="ordo_review_request_log"]/index[@referenceId="ORDO_REVIEW_REQUEST_LOG_CUSTOMER_ID"]'
        );
        self::assertIsArray($indexes);
        self::assertCount(1, $indexes);

        $columns = [];
        foreach ($indexes[0]->column as $column) {
            $columns[] = (string) $column['name'];
        }
        self::assertSame('btree', (string) $indexes[0]['indexType']);
        self::assertSame(['customer_id'], $columns);
    }

    public function testWhitelistListsTheIndex(): void
    {
        $whitelist = json_decode(
            (string) file_get_contents(__DIR__ . '/../../../etc/db_schema_whitelist.json'),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        self::assertTrue($whitelist['ordo_review_request_log']['index']['ORDO_REVIEW_REQUEST_LOG_CUSTOMER_ID']);
    }
}
