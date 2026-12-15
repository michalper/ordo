<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\I18n;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Guards the i18n/*.csv dictionaries. A key listed twice is not an error for Magento - the later
 * row silently wins - so a duplicate added for a new feature can quietly change the translation
 * of an existing, unrelated label (this happened once with "Minimum cart subtotal").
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
}
