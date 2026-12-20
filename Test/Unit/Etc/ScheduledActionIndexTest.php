<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Etc;

use PHPUnit\Framework\TestCase;

/**
 * The resume cron reads ordo_campaign_scheduled_action WHERE executed_at IS NULL AND run_at <= now,
 * and the prune deletes WHERE executed_at < cutoff. An index led by executed_at serves both; the old
 * (run_at, executed_at) one made the resume cron walk every row that ever ran before now.
 */
class ScheduledActionIndexTest extends TestCase
{
    public function testDeclaresTheIndexLedByExecutedAtInsteadOfRunAt(): void
    {
        $schema = simplexml_load_file(__DIR__ . '/../../../etc/db_schema.xml');
        self::assertNotFalse($schema);

        $indexes = [];
        foreach ($schema->xpath('/schema/table[@name="ordo_campaign_scheduled_action"]/index') ?: [] as $index) {
            $columns = [];
            foreach ($index->column as $column) {
                $columns[] = (string) $column['name'];
            }
            $indexes[(string) $index['referenceId']] = $columns;
        }

        self::assertSame(['executed_at', 'run_at'], $indexes['ORDO_CAMPAIGN_SCHEDULED_ACTION_EXECUTED_AT_RUN_AT']);
        self::assertArrayNotHasKey('ORDO_CAMPAIGN_SCHEDULED_ACTION_RUN_AT_EXECUTED_AT', $indexes);
    }

    public function testWhitelistKeepsTheOldNameSoUpgradeDropsItAndListsTheNewOne(): void
    {
        $whitelist = json_decode(
            (string) file_get_contents(__DIR__ . '/../../../etc/db_schema_whitelist.json'),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        $indexes = $whitelist['ordo_campaign_scheduled_action']['index'];
        self::assertTrue($indexes['ORDO_CAMPAIGN_SCHEDULED_ACTION_RUN_AT_EXECUTED_AT']);
        self::assertTrue($indexes['ORDO_CAMPAIGN_SCHEDULED_ACTION_EXECUTED_AT_RUN_AT']);
    }
}
