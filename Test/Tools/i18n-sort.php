<?php
/**
 * Sorts every i18n/*.csv dictionary by its source text (byte order) and ends every row with
 * CRLF. Run it after adding translations anywhere in a file:
 *
 *     php Test/Tools/i18n-sort.php
 *
 * Why: when every PR appends its new strings at the end of all 20 dictionaries, any two
 * open PRs conflict on the same last lines of every file. Sorted files put each new string in
 * its own alphabetical place, so parallel PRs touch different parts of the file. The order and
 * line endings are enforced by Test/Unit/I18n/TranslationCsvTest.php. See
 * docs/adr/0100-sorted-translation-files.md.
 *
 * Each row is moved as its exact original bytes (only its line ending is normalized), so a
 * quoted value containing a line break stays one row and no quoting is changed.
 *
 * Errors are thrown rather than `exit`ed (still a non-zero exit code): the Marketplace code
 * sniffer (composer phpcs-marketplace-check) scans Test/ too and rejects exit/echo.
 */
declare(strict_types=1);

$dir = $argv[1] ?? __DIR__ . '/../../i18n';
$files = glob(rtrim($dir, '/') . '/*.csv') ?: [];
if ($files === []) {
    throw new RuntimeException("i18n-sort: no CSV files in $dir");
}

foreach ($files as $file) {
    $handle = fopen($file, 'rb');
    if ($handle === false) {
        throw new RuntimeException("i18n-sort: cannot read $file");
    }
    $content = (string) stream_get_contents($handle);
    rewind($handle);

    $rows = [];
    $start = 0;
    while (($row = fgetcsv($handle, null, ',', '"', '')) !== false) {
        $end = (int) ftell($handle);
        $raw = rtrim(substr($content, $start, $end - $start), "\r\n");
        $start = $end;
        if ($raw === '' || ($row[0] ?? '') === '' || $row[0] === null) {
            continue;
        }
        $rows[] = ['key' => (string) $row[0], 'raw' => $raw];
    }
    fclose($handle);

    usort($rows, static fn (array $a, array $b): int => strcmp($a['key'], $b['key']));
    $sorted = implode('', array_map(static fn (array $r): string => $r['raw'] . "\r\n", $rows));

    if ($sorted !== $content) {
        file_put_contents($file, $sorted);
        fwrite(STDOUT, 'sorted ' . basename($file) . ' (' . count($rows) . " rows)\n");
    }
}
