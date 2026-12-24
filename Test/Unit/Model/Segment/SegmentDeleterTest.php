<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\Segment;

use Magento\Framework\Exception\LocalizedException;
use Ordo\Automation\Model\ResourceModel\Segment as SegmentResource;
use Ordo\Automation\Model\Segment;
use Ordo\Automation\Model\Segment\SegmentDeleter;
use Ordo\Automation\Model\Segment\SegmentUsage;
use PHPUnit\Framework\TestCase;

class SegmentDeleterTest extends TestCase
{
    public function testDeletesASegmentNothingUses(): void
    {
        $segment = $this->segment();
        $usage = $this->createMock(SegmentUsage::class);
        $usage->expects(self::once())->method('describe')->with(5)->willReturn([]);
        $resource = $this->createMock(SegmentResource::class);
        $resource->expects(self::once())->method('delete')->with(self::identicalTo($segment));

        (new SegmentDeleter($resource, $usage))->delete($segment);
    }

    public function testKeepsAUsedSegmentAndSaysWhereItIsUsed(): void
    {
        $usage = $this->createStub(SegmentUsage::class);
        $usage->method('describe')->willReturn(['campaign "A"', 'segment "B"']);
        $resource = $this->createMock(SegmentResource::class);
        $resource->expects(self::never())->method('delete');

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage(
            '"VIP" is still used by: campaign "A", segment "B". Remove it there first.'
        );

        (new SegmentDeleter($resource, $usage))->delete($this->segment());
    }

    private function segment(): Segment
    {
        $segment = $this->createStub(Segment::class);
        $segment->method('getEntityId')->willReturn(5);
        $segment->method('getName')->willReturn('VIP');

        return $segment;
    }
}
