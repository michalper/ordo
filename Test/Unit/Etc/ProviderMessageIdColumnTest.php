<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Etc;

use PHPUnit\Framework\TestCase;

/**
 * An email's id is 40 characters plus the shop's domain, and opens, clicks and returns are found by
 * the whole id. MySQL cuts a longer value off without an error, so a 64 character column lost them
 * for every shop with a domain over 24 characters.
 */
class ProviderMessageIdColumnTest extends TestCase
{
    public function testTheColumnHoldsAnIdWithALongDomain(): void
    {
        $schema = simplexml_load_file(__DIR__ . '/../../../etc/db_schema.xml');
        self::assertNotFalse($schema);

        foreach (['ordo_message_log', 'ordo_conversation_message'] as $table) {
            $columns = $schema->xpath("/schema/table[@name='{$table}']/column[@name='provider_message_id']");
            self::assertIsArray($columns);
            self::assertCount(1, $columns);
            self::assertSame('255', (string) $columns[0]['length'], $table);
        }
    }
}
