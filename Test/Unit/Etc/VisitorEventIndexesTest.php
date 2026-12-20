<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Etc;

use PHPUnit\Framework\TestCase;

/**
 * ordo_visitor_event is written on every tracked storefront event. The customer_id/visitor_id +
 * created_at indexes also serve plain customer_id = ? / visitor_id = ? lookups through their
 * leading column, so separate single-column indexes on those columns only cost write time and
 * disk. Their old names must stay in the whitelist, or setup:upgrade would leave them in place on
 * installs that already have them.
 */
class VisitorEventIndexesTest extends TestCase
{
    public function testOnlyTheCompositeIdentityIndexesAreDeclared(): void
    {
        $schema = simplexml_load_file(__DIR__ . '/../../../etc/db_schema.xml');
        self::assertNotFalse($schema);

        $indexes = [];
        foreach ((array) $schema->xpath('/schema/table[@name="ordo_visitor_event"]/index') as $index) {
            $columns = [];
            foreach ($index->column as $column) {
                $columns[] = (string) $column['name'];
            }
            $indexes[(string) $index['referenceId']] = $columns;
        }

        self::assertSame([
            'ORDO_VISITOR_EVENT_CREATED_AT' => ['created_at'],
            'ORDO_VISITOR_EVENT_TYPE_KEY_CREATED_AT' => ['event_type', 'event_key', 'created_at'],
            'ORDO_VISITOR_EVENT_CUSTOMER_ID_CREATED_AT' => ['customer_id', 'created_at'],
            'ORDO_VISITOR_EVENT_VISITOR_ID_CREATED_AT' => ['visitor_id', 'created_at'],
        ], $indexes);
    }

    public function testTheDroppedIndexNamesStayWhitelisted(): void
    {
        $whitelist = json_decode(
            (string) file_get_contents(__DIR__ . '/../../../etc/db_schema_whitelist.json'),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        self::assertTrue($whitelist['ordo_visitor_event']['index']['ORDO_VISITOR_EVENT_VISITOR_ID']);
        self::assertTrue($whitelist['ordo_visitor_event']['index']['ORDO_VISITOR_EVENT_CUSTOMER_ID']);
    }
}
