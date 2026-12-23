<?php

declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\I18n;

use PHPUnit\Framework\Attributes\DataProviderExternal;
use PHPUnit\Framework\TestCase;

/**
 * Every text the module marks for translation needs a row in each language file. Without this check
 * a new text silently stays in English.
 */
class SourceTextsTranslatedTest extends TestCase
{
    private const string MODULE_DIR = __DIR__ . '/../../..';

    private const array NOT_TRANSLATABLE = ['...', 'TikTok'];

    /** @var array<string, string>|null text => file it comes from */
    private static ?array $texts = null;

    #[DataProviderExternal(ListingTextsTranslatedTest::class, 'translatedDictionaries')]
    public function testEveryTextIsTranslated(string $dictionary): void
    {
        $handle = fopen($dictionary, 'rb');
        self::assertNotFalse($handle);

        $known = array_fill_keys(self::NOT_TRANSLATABLE, true);
        while (($row = fgetcsv($handle, null, ',', '"', '')) !== false) {
            $known[(string) ($row[0] ?? '')] = true;
        }
        fclose($handle);

        self::assertSame([], array_diff_key(self::sourceTexts(), $known), basename($dictionary));
    }

    public function testTextsAreFoundInEveryKindOfFile(): void
    {
        $texts = self::sourceTexts();

        self::assertArrayHasKey('This %1 no longer exists.', $texts, 'PHP class');
        self::assertArrayHasKey('Email Preferences', $texts, 'template');
        self::assertArrayHasKey('Signup IP', $texts, 'XML');
        self::assertArrayHasKey('Duplicate', $texts, 'script');
    }

    /**
     * Magento translates a label or comment of a setting only when its translate attribute names it.
     */
    public function testEverySettingTextIsMarkedForTranslation(): void
    {
        $settings = simplexml_load_file(self::MODULE_DIR . '/etc/adminhtml/system.xml');
        self::assertNotFalse($settings);

        $unmarked = [];
        foreach ($settings->xpath('//section | //group | //field') ?: [] as $element) {
            foreach (['label', 'comment'] as $name) {
                $marked = in_array($name, explode(' ', (string) $element['translate']), true);
                if (!$marked && trim((string) $element->{$name}) !== '') {
                    $unmarked[] = (string) $element->{$name};
                }
            }
        }

        self::assertSame([], $unmarked);
    }

    /**
     * @return array<string, string>
     */
    private static function sourceTexts(): array
    {
        if (self::$texts !== null) {
            return self::$texts;
        }

        self::$texts = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveCallbackFilterIterator(
            new \RecursiveDirectoryIterator(self::MODULE_DIR, \FilesystemIterator::SKIP_DOTS),
            static fn (\SplFileInfo $file): bool => !in_array(
                $file->getFilename(),
                ['Test', 'vendor', 'node_modules', 'docs', 'lib'],
                true
            ) && !str_starts_with($file->getFilename(), '.')
        ));
        foreach ($files as $file) {
            if (!$file instanceof \SplFileInfo) {
                continue;
            }

            $source = static fn (): string => (string) file_get_contents($file->getPathname());
            $found = match ($file->getExtension()) {
                'php', 'phtml' => self::phpTexts($source()),
                'xml' => self::xmlTexts($source()),
                'js' => self::scriptTexts($source()),
                default => [],
            };
            self::$texts += array_fill_keys($found, $file->getFilename());
        }

        return self::$texts;
    }

    /**
     * Texts given to __() as a literal, also when split with dots.
     *
     * @return list<string>
     */
    private static function phpTexts(string $source): array
    {
        $tokens = array_values(array_filter(
            \PhpToken::tokenize($source),
            static fn (\PhpToken $token): bool => !$token->isIgnorable()
        ));
        $texts = [];
        foreach ($tokens as $i => $token) {
            if ($token->text !== '__' || ($tokens[$i + 1]->text ?? '') !== '(') {
                continue;
            }

            $text = '';
            for ($j = $i + 2; ($tokens[$j] ?? null)?->is(T_CONSTANT_ENCAPSED_STRING); $j += 2) {
                $quote = $tokens[$j]->text[0];
                $text .= str_replace(['\\' . $quote, '\\\\'], [$quote, '\\'], substr($tokens[$j]->text, 1, -1));
                if (($tokens[$j + 1]->text ?? '') !== '.') {
                    break;
                }
            }

            if ($text !== '') {
                $texts[] = $text;
            }
        }

        return $texts;
    }

    /**
     * @return list<string>
     */
    private static function xmlTexts(string $source): array
    {
        $document = simplexml_load_string($source);
        $texts = [];
        foreach ($document ? ($document->xpath('//*[@translate]') ?: []) : [] as $element) {
            $names = (string) $element['translate'];
            $marked = $names === 'true' ? [$element] : [];
            foreach ($names === 'true' ? [] : explode(' ', $names) as $name) {
                $marked[] = $element->{$name};
            }

            foreach ($marked as $text) {
                $texts[] = trim((string) preg_replace('/\s+/', ' ', (string) $text));
            }
        }

        return array_values(array_filter($texts, static fn (string $text): bool => $text !== ''));
    }

    /**
     * @return list<string>
     */
    private static function scriptTexts(string $source): array
    {
        preg_match_all("/\\\$t\\(\\s*'((?:[^'\\\\]|\\\\.)*)'/", $source, $matches);

        return array_map(static fn (string $text): string => str_replace("\\'", "'", $text), $matches[1]);
    }
}
