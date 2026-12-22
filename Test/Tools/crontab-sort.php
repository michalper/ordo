<?php
/**
 * Sorts the jobs of each group in etc/crontab.xml by job name. Run it after adding a cron job anywhere in the
 * file:
 *
 *     php Test/Tools/crontab-sort.php
 *
 * Why: new jobs used to go next to "similar" ones (every prune job after the last prune job), so
 * any two open PRs that each added a job wrote the same lines and conflicted. Sorted jobs put each
 * new job in its own alphabetical place, the same fix as the sorted i18n files
 * (docs/adr/0100-sorted-translation-files.md). The order is enforced by
 * Test/Unit/Etc/CrontabJobsSortedTest.php. The order of jobs in the file has no effect on when
 * they run: only each job's <schedule> does.
 *
 * Each job moves as its exact original text, together with any comment lines right above it.
 *
 * Errors are thrown rather than `exit`ed (still a non-zero exit code): the Marketplace code
 * sniffer (composer phpcs-marketplace-check) scans Test/ too and rejects exit/echo.
 */
declare(strict_types=1);

$file = $argv[1] ?? __DIR__ . '/../../etc/crontab.xml';
$content = file_get_contents($file);
if ($content === false) {
    throw new RuntimeException("crontab-sort: cannot read $file");
}

// One chunk = optional comment lines + one <job ...>...</job> block, each with its indentation.
$pattern = '~\G((?:[ \t]*<!--.*?-->[ \t]*\n)*[ \t]*<job\s[^>]*\bname="([^"]+)".*?</job>[ \t]*\n)~s';
$sortedCount = 0;
$sortGroup = static function (array $group) use ($pattern, &$sortedCount): string {
    [, $open, $body, $close] = $group;
    if (preg_match_all($pattern, $body, $matches, PREG_SET_ORDER) === false) {
        throw new RuntimeException('crontab-sort: cannot parse jobs');
    }
    $jobs = [];
    $consumed = 0;
    foreach ($matches as $match) {
        $jobs[] = ['name' => $match[2], 'raw' => $match[1]];
        $consumed += strlen($match[1]);
    }
    if ($consumed !== strlen($body)) {
        throw new RuntimeException(
            'crontab-sort: unexpected text between jobs near: ' . substr($body, $consumed, 80)
        );
    }

    usort($jobs, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));
    $sortedCount += count($jobs);

    return $open . implode('', array_column($jobs, 'raw')) . $close;
};
$sorted = preg_replace_callback('~(<group id="[^"]+">\n)(.*?)(    </group>)~s', $sortGroup, $content, -1, $groups);
if ($sorted === null || $groups === 0) {
    throw new RuntimeException("crontab-sort: no <group> in $file");
}

if ($sorted !== $content) {
    file_put_contents($file, $sorted);
    fwrite(STDOUT, 'sorted ' . basename($file) . ' (' . $sortedCount . " jobs)\n");
}
