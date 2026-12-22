<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Etc;

use PHPUnit\Framework\TestCase;

/**
 * Cron jobs stay sorted by name so that two PRs adding a job each write a different part of
 * etc/crontab.xml instead of conflicting on the same lines. Fix with
 * `php Test/Tools/crontab-sort.php`.
 */
class CrontabJobsSortedTest extends TestCase
{
    public function testJobsAreSortedByName(): void
    {
        $crontab = simplexml_load_file(__DIR__ . '/../../../etc/crontab.xml');
        self::assertNotFalse($crontab);

        $groupCount = 0;
        foreach ($crontab->group as $group) {
            $groupCount++;
            $names = [];
            foreach ($group->job as $job) {
                $names[] = (string) $job['name'];
            }
            $sorted = $names;
            sort($sorted, SORT_STRING);

            self::assertSame(
                $sorted,
                $names,
                'etc/crontab.xml jobs are not sorted by name - run `php Test/Tools/crontab-sort.php`'
            );
        }
        self::assertGreaterThan(0, $groupCount);
    }
}
