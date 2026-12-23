<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\I18n;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The description above every admin list, its "nothing here yet" text and the button next to it are
 * layout arguments. Nothing reported them while they were missing from every dictionary, so these
 * pages stayed in English in all languages.
 */
class ListingTextsTranslatedTest extends TestCase
{
    private const string MODULE_DIR = __DIR__ . '/../../..';

    /**
     * @return array<string, array{string}>
     */
    public static function translatedDictionaries(): array
    {
        $cases = [];
        foreach (glob(self::MODULE_DIR . '/i18n/*.csv') ?: [] as $file) {
            // en_US holds only the texts that differ from the source.
            if (basename($file) !== 'en_US.csv') {
                $cases[basename($file)] = [$file];
            }
        }

        return $cases;
    }

    /**
     * Magento caches the layout for all languages together, so a text translated there would stay in
     * the language of whoever opened the page first. The templates translate these texts instead.
     */
    public function testListingTextsAreNotTranslatedInTheLayout(): void
    {
        self::assertNotEmpty(self::listingTexts());
        self::assertSame([], array_keys(array_filter(self::listingTexts())), 'Remove translate="true"');
    }

    #[DataProvider('translatedDictionaries')]
    public function testListingTextsAreTranslated(string $file): void
    {
        $handle = fopen($file, 'rb');
        self::assertNotFalse($handle);

        $known = [];
        while (($row = fgetcsv($handle, null, ',', '"', '')) !== false) {
            $known[(string) ($row[0] ?? '')] = true;
        }
        fclose($handle);

        self::assertSame([], array_keys(array_diff_key(self::listingTexts(), $known)), basename($file));
    }

    /**
     * @return array<string, bool> text => whether the layout translates it
     */
    private static function listingTexts(): array
    {
        $texts = [];
        foreach (glob(self::MODULE_DIR . '/view/adminhtml/layout/*.xml') ?: [] as $file) {
            $layout = simplexml_load_file($file);
            $names = '@name="intro_text" or @name="hint_text" or @name="cta_label"'
                . ' or @name="entity_label" or @name="button_label"';
            foreach ($layout ? ($layout->xpath("//argument[$names]") ?: []) : [] as $argument) {
                $texts[(string) $argument] = isset($argument['translate']);
            }
        }

        return $texts;
    }
}
