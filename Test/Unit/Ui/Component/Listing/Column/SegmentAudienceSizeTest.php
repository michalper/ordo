<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Ui\Component\Listing\Column;

use Magento\Framework\View\Element\UiComponent\ContextInterface;
use Magento\Framework\View\Element\UiComponent\Processor;
use Magento\Framework\View\Element\UiComponentFactory;
use Ordo\Automation\Model\Segment\AudienceSizeRecountState;
use Ordo\Automation\Ui\Component\Listing\Column\SegmentAudienceSize;
use PHPUnit\Framework\TestCase;

class SegmentAudienceSizeTest extends TestCase
{
    public function testReturnsTheDataSourceUnchangedWithoutItems(): void
    {
        self::assertSame(['data' => ['totalRecords' => 0]], $this->makeColumn()->prepareDataSource(['data' => ['totalRecords' => 0]]));
    }

    public function testMarksOnlySegmentsWithARecountInProgress(): void
    {
        $result = $this->makeColumn()->prepareDataSource(['data' => ['items' => [
            ['entity_id' => 1, 'estimated_audience_size' => '12', 'audience_size_status' => 'idle', 'audience_size_requested_at' => null],
            ['entity_id' => 2, 'estimated_audience_size' => '7', 'audience_size_status' => 'queued', 'audience_size_requested_at' => '2026-01-01 11:59:00'],
            ['entity_id' => 3, 'estimated_audience_size' => null, 'audience_size_status' => 'running', 'audience_size_requested_at' => '2026-01-01 11:59:00'],
            ['entity_id' => 4, 'estimated_audience_size' => '5', 'audience_size_status' => 'running', 'audience_size_requested_at' => '2026-01-01 09:00:00'],
            ['entity_id' => 5],
        ]]]);

        self::assertSame(
            ['12', '7 (recalculating...)', '(recalculating...)', '5', null],
            array_map(static fn (array $item): mixed => $item['estimated_audience_size'] ?? null, $result['data']['items'])
        );
        self::assertSame(2, $result['data']['items'][1]['entity_id']);
    }

    private function makeColumn(): SegmentAudienceSize
    {
        $context = $this->createStub(ContextInterface::class);
        $context->method('getProcessor')->willReturn($this->createStub(Processor::class));

        $state = $this->createStub(AudienceSizeRecountState::class);
        $state->method('effectiveStatus')->willReturnMap([
            ['idle', null, 'idle'],
            ['queued', '2026-01-01 11:59:00', 'queued'],
            ['running', '2026-01-01 11:59:00', 'running'],
            ['running', '2026-01-01 09:00:00', 'idle'],
            ['', null, 'idle'],
        ]);

        $column = new SegmentAudienceSize($context, $this->createStub(UiComponentFactory::class), $state);
        $column->setData('name', 'estimated_audience_size');

        return $column;
    }
}
