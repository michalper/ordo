<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Etc;

use PHPUnit\Framework\TestCase;

/**
 * The fallback cron reads ordo_abandoned_cart_reminder_log WHERE fallback_sent_at IS NULL AND
 * sent_at BETWEEN two dates; the index has to lead with those two columns, and the old
 * (fallback_sent_at, message_log_id) one stays whitelisted so the upgrade drops it.
 */
class AbandonedCartLogFallbackIndexTest extends TestCase
{
    public function testIndexCoversTheFallbackDueRange(): void
    {
        $schema = simplexml_load_file(__DIR__ . '/../../../etc/db_schema.xml');
        self::assertNotFalse($schema);

        $indexes = [];
        foreach ($schema->xpath('/schema/table[@name="ordo_abandoned_cart_reminder_log"]/index') ?: [] as $index) {
            $columns = [];
            foreach ($index->column as $column) {
                $columns[] = (string) $column['name'];
            }
            $indexes[] = $columns;
        }

        self::assertContains(['fallback_sent_at', 'sent_at'], $indexes);
        self::assertNotContains(['fallback_sent_at', 'message_log_id'], $indexes);
    }

    public function testWhitelistListsTheNewIndexAndKeepsTheOldOne(): void
    {
        $whitelist = json_decode(
            (string) file_get_contents(__DIR__ . '/../../../etc/db_schema_whitelist.json'),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        $indexes = $whitelist['ordo_abandoned_cart_reminder_log']['index'];
        self::assertTrue($indexes['ORDO_ABANDONED_CART_REMINDER_LOG_FALLBACK_SENT_AT_SENT_AT']);
        self::assertTrue($indexes['ORDO_ABANDONED_CART_REMINDER_LOG_FALLBACK_SENT_AT_MESSAGE_LOG_ID']);
    }
}
