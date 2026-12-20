<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Etc;

use PHPUnit\Framework\TestCase;

/**
 * A trigger claim belongs to one campaign: deleting the campaign must delete its claims instead
 * of leaving them behind forever.
 */
class TriggerClaimCampaignForeignKeysTest extends TestCase
{
    private const array TABLES = [
        'ordo_customer_inactive_trigger_claim' => [
            'ORDO_INACTIVE_CLAIM_CAMPAIGN_ID_CAMPAIGN_ENTITY_ID',
            'FK_748E3386FA597A64A8D8A297270C43B9',
            'ORDO_CUSTOMER_INACTIVE_TRIGGER_CLAIM_CAMPAIGN_ID',
        ],
        'ordo_customer_anniversary_trigger_claim' => [
            'ORDO_ANNIVERSARY_CLAIM_CAMPAIGN_ID_CAMPAIGN_ENTITY_ID',
            'FK_AA6EB7274A3678D693E6E569D39E3844',
            'ORDO_CUSTOMER_ANNIVERSARY_TRIGGER_CLAIM_CAMPAIGN_ID',
        ],
        'ordo_segment_blast_trigger_claim' => [
            'ORDO_SEGMENT_BLAST_CLAIM_CAMPAIGN_ID_CAMPAIGN_ENTITY_ID',
            'FK_912591EDAE06AAB9F6E4B2E2DE61EDF1',
            'ORDO_SEGMENT_BLAST_TRIGGER_CLAIM_CAMPAIGN_ID',
        ],
    ];

    public function testEachClaimTableCascadesWithItsCampaign(): void
    {
        $schema = simplexml_load_file(__DIR__ . '/../../../etc/db_schema.xml');
        self::assertNotFalse($schema);

        foreach (self::TABLES as $table => [$referenceId]) {
            $constraint = $schema->xpath(sprintf(
                '/schema/table[@name="%s"]/constraint[@referenceId="%s"]',
                $table,
                $referenceId
            ))[0] ?? null;
            self::assertNotNull($constraint, $table);
            self::assertSame(
                ['foreign', 'campaign_id', 'ordo_campaign', 'entity_id', 'CASCADE'],
                [
                    (string) $constraint->attributes('xsi', true)->type,
                    (string) $constraint['column'],
                    (string) $constraint['referenceTable'],
                    (string) $constraint['referenceColumn'],
                    (string) $constraint['onDelete'],
                ],
                $table
            );
        }
    }

    public function testWhitelistListsEachForeignKeyAndItsIndex(): void
    {
        $whitelist = json_decode(
            (string) file_get_contents(__DIR__ . '/../../../etc/db_schema_whitelist.json'),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        foreach (self::TABLES as $table => [, $foreignKeyName, $indexName]) {
            self::assertTrue($whitelist[$table]['constraint'][$foreignKeyName], $table);
            self::assertTrue($whitelist[$table]['index'][$indexName], $table);
        }
    }
}
