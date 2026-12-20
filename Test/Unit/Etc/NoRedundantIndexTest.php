<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Etc;

use PHPUnit\Framework\TestCase;

/**
 * AGENTS.md "Performance rules": don't add an index that is a prefix of another index on the same
 * table. MySQL can use the longer index for every lookup the prefix one serves, so the prefix
 * index only costs disk and slows every insert and update.
 */
class NoRedundantIndexTest extends TestCase
{
    /**
     * Dropped as redundant; they stay in the whitelist so setup:upgrade removes them from
     * existing installs.
     */
    private const array DROPPED = [
        'ordo_price_watch_subscription' => [
            'ORDO_PRICE_WATCH_SUBSCRIPTION_CUSTOMER_ID',
            'ORDO_PRICE_WATCH_SUBSCRIPTION_VISITOR_ID',
        ],
        'ordo_order_approval' => ['ORDO_ORDER_APPROVAL_STATUS'],
        'ordo_referral' => ['ORDO_REFERRAL_REFERRER_CUSTOMER_ID'],
    ];

    private function schema(): \SimpleXMLElement
    {
        $schema = simplexml_load_file(__DIR__ . '/../../../etc/db_schema.xml');
        self::assertNotFalse($schema);

        return $schema;
    }

    public function testNoPlainIndexIsALeftmostPrefixOfAnotherIndexOnTheSameTable(): void
    {
        $redundant = [];
        foreach ($this->schema()->table as $table) {
            $keys = [];
            foreach ($table->index as $index) {
                $keys[] = ['index', (string) $index['referenceId'], self::columns($index)];
            }
            foreach ($table->constraint as $constraint) {
                $type = (string) $constraint->attributes('xsi', true)->type;
                if ($type === 'unique' || $type === 'primary') {
                    $keys[] = [$type, (string) $constraint['referenceId'], self::columns($constraint)];
                }
            }

            foreach ($keys as [$kind, $name, $columns]) {
                if ($kind !== 'index') {
                    continue;
                }
                foreach ($keys as [, $otherName, $otherColumns]) {
                    $isPrefix = count($otherColumns) >= count($columns)
                        && array_slice($otherColumns, 0, count($columns)) === $columns;
                    if ($otherName !== $name && $isPrefix) {
                        $redundant[] = sprintf('%s.%s is covered by %s', $table['name'], $name, $otherName);
                    }
                }
            }
        }

        self::assertSame([], $redundant);
    }

    public function testDroppedIndexesAreGoneFromTheSchemaButStayWhitelisted(): void
    {
        $schema = $this->schema();
        $whitelist = json_decode(
            (string) file_get_contents(__DIR__ . '/../../../etc/db_schema_whitelist.json'),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        foreach (self::DROPPED as $table => $names) {
            foreach ($names as $name) {
                self::assertSame(
                    [],
                    $schema->xpath(sprintf('/schema/table[@name="%s"]/index[@referenceId="%s"]', $table, $name))
                );
                self::assertTrue($whitelist[$table]['index'][$name]);
            }
        }
    }

    /**
     * @return list<string>
     */
    private static function columns(\SimpleXMLElement $key): array
    {
        $columns = [];
        foreach ($key->column as $column) {
            $columns[] = (string) $column['name'];
        }

        return $columns;
    }
}
