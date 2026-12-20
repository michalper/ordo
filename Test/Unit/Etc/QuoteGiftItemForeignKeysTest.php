<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Etc;

use PHPUnit\Framework\TestCase;

/**
 * A free gift row belongs to one cart line: when the customer removes the line, or Magento's
 * expired-quote cleanup deletes the whole cart, the gift row must go with it instead of staying
 * behind forever.
 */
class QuoteGiftItemForeignKeysTest extends TestCase
{
    public function testGiftRowsCascadeWithTheirCartAndCartLine(): void
    {
        $schema = simplexml_load_file(__DIR__ . '/../../../etc/db_schema.xml');
        self::assertNotFalse($schema);

        $foreignKeys = [];
        foreach ($schema->xpath('/schema/table[@name="ordo_quote_gift_item"]/constraint') ?: [] as $constraint) {
            if ((string) $constraint->attributes('xsi', true)->type !== 'foreign') {
                continue;
            }
            $foreignKeys[(string) $constraint['referenceId']] = [
                (string) $constraint['column'],
                (string) $constraint['referenceTable'],
                (string) $constraint['referenceColumn'],
                (string) $constraint['onDelete'],
            ];
        }

        self::assertSame([
            'ORDO_QUOTE_GIFT_ITEM_QUOTE_ID_QUOTE_ENTITY_ID' => ['quote_id', 'quote', 'entity_id', 'CASCADE'],
            'ORDO_QUOTE_GIFT_ITEM_QUOTE_ITEM_ID_QUOTE_ITEM_ITEM_ID' => [
                'quote_item_id',
                'quote_item',
                'item_id',
                'CASCADE',
            ],
        ], $foreignKeys);
    }

    public function testWhitelistListsBothForeignKeys(): void
    {
        $whitelist = json_decode(
            (string) file_get_contents(__DIR__ . '/../../../etc/db_schema_whitelist.json'),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        $constraints = $whitelist['ordo_quote_gift_item']['constraint'];
        self::assertTrue($constraints['ORDO_QUOTE_GIFT_ITEM_QUOTE_ID_QUOTE_ENTITY_ID']);
        self::assertTrue($constraints['ORDO_QUOTE_GIFT_ITEM_QUOTE_ITEM_ID_QUOTE_ITEM_ITEM_ID']);
    }
}
