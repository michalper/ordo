<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\Recommendation;

use Ordo\Automation\Model\Recommendation\RenderedProductIds;
use PHPUnit\Framework\TestCase;

class RenderedProductIdsTest extends TestCase
{
    public function testRecordsNothingOutsideBeginEnd(): void
    {
        $ids = new RenderedProductIds();
        $ids->record(1);

        self::assertSame([], $ids->end());
    }

    public function testReturnsEachRecordedIdOnceAndStopsRecordingAfterEnd(): void
    {
        $ids = new RenderedProductIds();
        $ids->begin();
        $ids->record(3);
        $ids->record(1);
        $ids->record(3);

        self::assertSame([3, 1], $ids->end());

        $ids->record(5);
        self::assertSame([], $ids->end());
    }

    public function testBeginStartsFromEmpty(): void
    {
        $ids = new RenderedProductIds();
        $ids->begin();
        $ids->record(3);
        $ids->begin();

        self::assertSame([], $ids->end());
    }
}
