<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Changelog;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Guards changelog.d/ (see its README.md): scripts/changelog-assemble.sh only picks up fragments
 * in the known section folders, so one in a mistyped folder would be silently left out of the
 * release, and a fragment that isn't plain bullets would break the assembled section's shape.
 */
class ChangelogFragmentsTest extends TestCase
{
    private const ROOT = __DIR__ . '/../../..';
    private const SECTIONS = ['added', 'changed', 'deprecated', 'removed', 'fixed', 'security'];

    /**
     * @return array<string, array{string}>
     */
    public static function fragments(): array
    {
        $cases = [];
        foreach (glob(self::ROOT . '/changelog.d/*/*') ?: [] as $file) {
            if (basename($file) !== '.gitkeep') {
                $cases[substr($file, strlen(self::ROOT) + 1)] = [$file];
            }
        }

        return $cases;
    }

    public function testEveryFileInChangelogDirIsAFragmentInAKnownSection(): void
    {
        $unexpected = [];
        foreach (glob(self::ROOT . '/changelog.d/*') ?: [] as $path) {
            $name = basename($path);
            if ($name === 'README.md' || (is_dir($path) && in_array($name, self::SECTIONS, true))) {
                continue;
            }
            $unexpected[] = $name;
        }
        foreach (self::fragments() as [$file]) {
            if (!str_ends_with($file, '.md')) {
                $unexpected[] = basename(dirname($file)) . '/' . basename($file);
            }
        }

        self::assertSame([], $unexpected, 'changelog.d/ only holds README.md and <section>/<name>.md files.');
    }

    #[DataProvider('fragments')]
    public function testFragmentIsOnlyBullets(string $file): void
    {
        $lines = explode("\n", rtrim((string) file_get_contents($file)));

        self::assertStringStartsWith('- ', $lines[0], 'A fragment starts with a "- " bullet.');
        foreach ($lines as $number => $line) {
            self::assertMatchesRegularExpression(
                '/^(- |  \S)/',
                $line,
                sprintf('Line %d is neither a "- " bullet nor a two-space continuation.', $number + 1)
            );
        }
    }

    public function testUnreleasedSectionInChangelogStaysEmpty(): void
    {
        $changelog = (string) file_get_contents(self::ROOT . '/docs/CHANGELOG.md');

        self::assertMatchesRegularExpression(
            '/^## \[Unreleased\]\n\s*^## \[/m',
            $changelog,
            'Write unreleased changes as a changelog.d/ fragment, not under "## [Unreleased]".'
        );
    }
}
