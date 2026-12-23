<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\Campaign;

use Magento\Framework\Exception\LocalizedException;
use Ordo\Automation\Model\Campaign\TriggerStartDate;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class TriggerStartDateTest extends TestCase
{
    #[DataProvider('readableDates')]
    public function testARecognizableDateIsRewrittenToTheFormatTheScannerReads(string $typed, string $expected): void
    {
        self::assertSame(
            ['segment_id' => '3', 'scheduled_at' => $expected],
            json_decode((new TriggerStartDate())->normalize((string) json_encode([
                'segment_id' => '3',
                'scheduled_at' => $typed,
            ])), true)
        );
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function readableDates(): array
    {
        return [
            'already right' => ['2026-11-28 09:00:05', '2026-11-28 09:00:05'],
            'no seconds' => ['2026-11-28 09:30', '2026-11-28 09:30:00'],
            'with a T' => ['2026-11-28T09:30:15', '2026-11-28 09:30:15'],
            'with a T, no seconds' => ['2026-11-28T09:30', '2026-11-28 09:30:00'],
            'only a day' => ['2026-11-28', '2026-11-28 00:00:00'],
        ];
    }

    #[DataProvider('unreadableDates')]
    public function testAnythingElseIsRefused(mixed $typed): void
    {
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('2026-11-28 09:00:00');

        (new TriggerStartDate())->normalize((string) json_encode(['scheduled_at' => $typed]));
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function unreadableDates(): array
    {
        return [
            'day first' => ['28.11.2026 09:00'],
            'words' => ['tomorrow'],
            'a day that does not exist' => ['2026-02-30 09:00:00'],
            'an hour that does not exist' => ['2026-11-28 25:00:00'],
            'not even text' => [['2026-11-28']],
        ];
    }

    public function testParamsWithoutAStartDateStayAsTheyAre(): void
    {
        $date = new TriggerStartDate();

        self::assertSame('{}', $date->normalize('{}'));
        self::assertSame('{"segment_id":"3"}', $date->normalize('{"segment_id":"3"}'));
        self::assertSame('{"scheduled_at":""}', $date->normalize('{"scheduled_at":""}'));
        self::assertSame('not json', $date->normalize('not json'));
    }
}
