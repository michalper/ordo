<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Etc;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Ordo cron jobs run in the module's own `ordo` cron group, in its own process, so a long Ordo run
 * never delays Magento's `default` group (docs/adr/0120). The long recalculations have a second
 * group, so they never delay Ordo's reminders and campaigns either (docs/adr/0142).
 */
class CronGroupTest extends TestCase
{
    public function testOnlyTheLongRecalculationsAreOutsideTheOrdoGroup(): void
    {
        $crontab = simplexml_load_file(__DIR__ . '/../../../etc/crontab.xml');
        self::assertNotFalse($crontab);

        $jobs = [];
        foreach ($crontab->group as $group) {
            foreach ($group->job as $job) {
                $jobs[(string) $group['id']][] = (string) $job['name'];
            }
        }

        self::assertSame(['ordo', 'ordo_recalculation'], array_keys($jobs));
        self::assertSame([
            'ordo_automation_recalculate_segment_audience_sizes',
            'ordo_automation_refresh_campaign_stats',
            'ordo_automation_refresh_co_purchase_index',
            'ordo_automation_refresh_product_feed',
        ], $jobs['ordo_recalculation']);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function groupProvider(): array
    {
        return ['ordo' => ['ordo'], 'ordo_recalculation' => ['ordo_recalculation']];
    }

    #[DataProvider('groupProvider')]
    public function testTheGroupRunsInItsOwnProcessAndToleratesLateStarts(string $groupId): void
    {
        $config = simplexml_load_file(__DIR__ . '/../../../etc/cron_groups.xml');
        self::assertNotFalse($config);

        $groups = $config->xpath(sprintf('/config/group[@id="%s"]', $groupId));
        self::assertIsArray($groups);
        self::assertCount(1, $groups);
        $group = $groups[0];

        self::assertSame('1', (string) $group->use_separate_process);
        self::assertSame('60', (string) $group->schedule_lifetime);
        self::assertSame('15', (string) $group->schedule_generate_every);
        self::assertSame('20', (string) $group->schedule_ahead_for);
    }
}
