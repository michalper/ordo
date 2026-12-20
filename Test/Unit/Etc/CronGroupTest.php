<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Etc;

use PHPUnit\Framework\TestCase;

/**
 * Every Ordo cron job runs in the module's own `ordo` cron group, in its own process, so a long
 * Ordo run never delays Magento's `default` group (docs/adr/0119).
 */
class CronGroupTest extends TestCase
{
    public function testEveryJobIsInTheOrdoGroup(): void
    {
        $crontab = simplexml_load_file(__DIR__ . '/../../../etc/crontab.xml');
        self::assertNotFalse($crontab);

        $groups = [];
        foreach ($crontab->group as $group) {
            $groups[] = (string) $group['id'];
        }
        self::assertSame(['ordo'], $groups);
        self::assertGreaterThan(0, count($crontab->group->job));
    }

    public function testOrdoGroupRunsInItsOwnProcessAndToleratesLateStarts(): void
    {
        $config = simplexml_load_file(__DIR__ . '/../../../etc/cron_groups.xml');
        self::assertNotFalse($config);

        $groups = $config->xpath('/config/group[@id="ordo"]');
        self::assertIsArray($groups);
        self::assertCount(1, $groups);
        $group = $groups[0];

        self::assertSame('1', (string) $group->use_separate_process);
        self::assertSame('60', (string) $group->schedule_lifetime);
        self::assertSame('15', (string) $group->schedule_generate_every);
        self::assertSame('20', (string) $group->schedule_ahead_for);
    }
}
