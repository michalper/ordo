<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Changelog;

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

    /**
     * One test over every fragment rather than a data provider: right after a release
     * changelog.d/ holds no fragments at all, and PHPUnit treats an empty data set as an error.
     */
    public function testEveryFragmentIsOnlyBullets(): void
    {
        $problems = [];
        foreach (self::fragments() as $name => [$file]) {
            $lines = explode("\n", rtrim((string) file_get_contents($file)));
            if (!str_starts_with($lines[0], '- ')) {
                $problems[] = sprintf('%s: does not start with a "- " bullet', $name);
            }
            foreach ($lines as $number => $line) {
                if (preg_match('/^(- |  \S)/', $line) !== 1) {
                    $problems[] = sprintf(
                        '%s line %d: neither a "- " bullet nor a two-space continuation',
                        $name,
                        $number + 1
                    );
                }
            }
        }

        self::assertSame([], $problems);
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
