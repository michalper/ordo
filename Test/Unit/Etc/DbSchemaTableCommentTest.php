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

    /**
     * MySQL drops a backslash from a comment, so the stored text never matches this file and
     * setup:db:status asks for setup:upgrade forever. Write class names with a slash.
     */
    public function testNoCommentContainsABackslash(): void
    {
        $schema = simplexml_load_file(__DIR__ . '/../../../etc/db_schema.xml');
        self::assertNotFalse($schema);

        $comments = $schema->xpath('//@comment');
        self::assertIsArray($comments);
        self::assertGreaterThan(500, count($comments));
        foreach ($comments as $comment) {
            self::assertStringNotContainsString('\\', (string) $comment);
        }
    }
}
