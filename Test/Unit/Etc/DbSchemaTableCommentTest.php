<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Etc;

use PHPUnit\Framework\TestCase;

/**
 * Magento quotes a column comment, but writes a table comment into its CREATE/ALTER TABLE
 * statement as is. An apostrophe in one breaks setup:install with a SQL syntax error - and only
 * a fresh install shows it, since an existing database with the table already created never
 * runs that statement again. This has reached CI twice.
 */
class DbSchemaTableCommentTest extends TestCase
{
    public function testNoTableCommentContainsAnApostrophe(): void
    {
        $schema = simplexml_load_file(__DIR__ . '/../../../etc/db_schema.xml');
        self::assertNotFalse($schema);

        $tables = 0;
        foreach ($schema->table as $table) {
            ++$tables;
            self::assertStringNotContainsString(
                "'",
                (string) $table['comment'],
                'Table ' . $table['name'] . ' has an apostrophe in its comment'
            );
        }
        self::assertGreaterThan(50, $tables);
    }
}
