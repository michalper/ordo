<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Etc;

use PHPUnit\Framework\TestCase;

/**
 * The cached shopping feed holds the whole catalogue as one XML document. A plain TEXT column
 * stops at 64 KB, which a store with a couple of thousand products already passes, and MySQL then
 * cut the feed off mid-item - Google got broken XML while the run was still logged as a success.
 */
class ProductFeedCacheColumnTest extends TestCase
{
    public function testFeedXmlColumnIsLongtext(): void
    {
        $schema = simplexml_load_file(__DIR__ . '/../../../etc/db_schema.xml');
        self::assertNotFalse($schema);

        $columns = $schema->xpath('/schema/table[@name="ordo_product_feed_cache"]/column[@name="xml"]');
        self::assertIsArray($columns);
        self::assertCount(1, $columns);
        self::assertSame('longtext', (string) $columns[0]->attributes('xsi', true)['type']);
    }
}
