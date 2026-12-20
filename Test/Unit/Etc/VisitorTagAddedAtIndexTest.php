<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Etc;

use PHPUnit\Framework\TestCase;

/**
 * Cron\PruneVisitorTags deletes ordo_visitor_tag WHERE added_at < cutoff in batches; without an
 * index on added_at every batch scans the whole table.
 */
class VisitorTagAddedAtIndexTest extends TestCase
{
    public function testDeclaresAndWhitelistsTheAddedAtIndex(): void
    {
        $schema = simplexml_load_file(__DIR__ . '/../../../etc/db_schema.xml');
        self::assertNotFalse($schema);
        $columns = [];
        foreach ($schema->xpath('/schema/table[@name="ordo_visitor_tag"]/index[@referenceId="ORDO_VISITOR_TAG_ADDED_AT"]/column') ?: [] as $column) {
            $columns[] = (string) $column['name'];
        }
        self::assertSame(['added_at'], $columns);

        $whitelist = json_decode(
            (string) file_get_contents(__DIR__ . '/../../../etc/db_schema_whitelist.json'),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
        self::assertTrue($whitelist['ordo_visitor_tag']['index']['ORDO_VISITOR_TAG_ADDED_AT']);
    }
}
