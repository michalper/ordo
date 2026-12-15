<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\I18n;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Guards the i18n/*.csv dictionaries. A key listed twice is not an error for Magento - the later
 * row silently wins - so a duplicate added for a new feature can quietly change the translation
 * of an existing, unrelated label (this happened once with "Minimum cart subtotal").
 *
 * Also keeps every dictionary sorted by source text with CRLF row endings, so parallel PRs add
 * their strings in different places instead of all conflicting on the end of the file -
 * `php Test/Tools/i18n-sort.php` fixes both (see docs/adr/0100-sorted-translation-files.md).
 */
class TranslationCsvTest extends TestCase
{
    private const I18N_DIR = __DIR__ . '/../../../i18n';

    /**
     * @return array<string, array{string}>
     */
    public static function csvFiles(): array
    {
        $files = glob(self::I18N_DIR . '/*.csv') ?: [];
        $cases = [];
        foreach ($files as $file) {
            $cases[basename($file)] = [$file];
        }

        return $cases;
    }

    public function testDictionariesExist(): void
    {
        self::assertNotEmpty(self::csvFiles());
    }

    #[DataProvider('csvFiles')]
    public function testNoKeyIsListedTwice(string $file): void
    {
        $handle = fopen($file, 'rb');
        self::assertNotFalse($handle);

        $lineByKey = [];
        $duplicates = [];
        $line = 0;
        while (($row = fgetcsv($handle, null, ',', '"', '')) !== false) {
            $line++;
            $key = (string) ($row[0] ?? '');
            if ($key === '') {
                continue;
            }
            if (isset($lineByKey[$key])) {
                $duplicates[] = sprintf('"%s" on lines %d and %d', $key, $lineByKey[$key], $line);
                continue;
            }
            $lineByKey[$key] = $line;
        }
        fclose($handle);

        self::assertSame([], $duplicates, basename($file) . ' lists a key more than once');
    }

    #[DataProvider('csvFiles')]
    public function testRowsAreSortedBySourceTextWithCrlfEndings(string $file): void
    {
        $content = (string) file_get_contents($file);
        $handle = fopen($file, 'rb');
        self::assertNotFalse($handle);

        $previous = null;
        $problems = [];
        $row = 0;
        while (($fields = fgetcsv($handle, null, ',', '"', '')) !== false) {
            $row++;
            $end = (int) ftell($handle);
            $key = (string) ($fields[0] ?? '');
            if ($key === '') {
                continue;
            }
            if (substr($content, $end - 2, 2) !== "\r\n") {
                $problems[] = sprintf('row %d ("%s") does not end with CRLF', $row, $key);
            }
            if ($previous !== null && strcmp($previous, $key) > 0) {
                $problems[] = sprintf('row %d ("%s") should come before "%s"', $row, $key, $previous);
            }
            $previous = $key;
        }
        fclose($handle);

        self::assertSame(
            [],
            array_slice($problems, 0, 5),
            basename($file) . ' is not sorted/normalized - run `php Test/Tools/i18n-sort.php`'
        );
    }
}
