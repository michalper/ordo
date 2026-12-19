<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Block\Adminhtml\Rfm\Grid\Column;

use Magento\Framework\View\Element\UiComponent\ContextInterface;
use Magento\Framework\View\Element\UiComponentFactory;
use Ordo\Automation\Block\Adminhtml\Rfm\Grid\Column\MatchingSegments;
use Ordo\Automation\Model\Segment\SegmentMemberStore;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class MatchingSegmentsTest extends TestCase
{
    private SegmentMemberStore&MockObject $memberStore;

    protected function setUp(): void
    {
        $this->memberStore = $this->createMock(SegmentMemberStore::class);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function makeColumn(array $data = []): MatchingSegments
    {
        return new MatchingSegments(
            $this->createStub(ContextInterface::class),
            $this->createStub(UiComponentFactory::class),
            $this->memberStore,
            [],
            $data
        );
    }

    public function testPrepareDataSourceReturnsUnchangedWhenThereAreNoItems(): void
    {
        $this->memberStore->expects(self::never())->method('fetchEnabledSegmentNamesByCustomer');

        self::assertSame(['data' => ['items' => []]], $this->makeColumn()->prepareDataSource(['data' => ['items' => []]]));
    }

    public function testPrepareDataSourceReturnsUnchangedWhenDataIsMissing(): void
    {
        $this->memberStore->expects(self::never())->method('fetchEnabledSegmentNamesByCustomer');

        self::assertSame([], $this->makeColumn()->prepareDataSource([]));
        self::assertSame(['data' => 'x'], $this->makeColumn()->prepareDataSource(['data' => 'x']));
        self::assertSame(['data' => ['items' => 'x']], $this->makeColumn()->prepareDataSource(['data' => ['items' => 'x']]));
    }

    public function testPrepareDataSourceLooksUpOnlyThePageCustomersAndJoinsTheirSegmentNames(): void
    {
        $this->memberStore->expects(self::once())
            ->method('fetchEnabledSegmentNamesByCustomer')
            ->with([10, 20, 30])
            ->willReturn([10 => ['VIP', 'Wholesale'], 30 => ['Lapsed']]);

        $result = $this->makeColumn(['name' => 'matching_segments'])->prepareDataSource([
            'data' => [
                'items' => [
                    ['entity_id' => '10'],
                    ['entity_id' => 20],
                    ['entity_id' => '30', 'other' => 'kept'],
                ],
                'totalRecords' => 3,
            ],
        ]);

        self::assertSame([
            'data' => [
                'items' => [
                    ['entity_id' => '10', 'matching_segments' => 'VIP, Wholesale'],
                    ['entity_id' => 20, 'matching_segments' => ''],
                    ['entity_id' => '30', 'other' => 'kept', 'matching_segments' => 'Lapsed'],
                ],
                'totalRecords' => 3,
            ],
        ], $result);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testPrepareDataSourceUsesTheConfiguredFieldNameAndFallsBackToTheDefault(): void
    {
        $this->memberStore->method('fetchEnabledSegmentNamesByCustomer')->willReturn([5 => ['VIP']]);
        $dataSource = ['data' => ['items' => [['entity_id' => 5]]]];

        self::assertSame(
            ['data' => ['items' => [['entity_id' => 5, 'segments_col' => 'VIP']]]],
            $this->makeColumn(['name' => 'segments_col'])->prepareDataSource($dataSource)
        );
        self::assertSame(
            ['data' => ['items' => [['entity_id' => 5, 'matching_segments' => 'VIP']]]],
            $this->makeColumn()->prepareDataSource($dataSource)
        );
    }

    public function testPrepareDataSourceSkipsNonArrayItemsAndRowsWithoutACustomerId(): void
    {
        $this->memberStore->expects(self::once())
            ->method('fetchEnabledSegmentNamesByCustomer')
            ->with([7])
            ->willReturn([7 => ['VIP'], 0 => ['never shown']]);

        $result = $this->makeColumn(['name' => 'matching_segments'])->prepareDataSource([
            'data' => ['items' => ['not-an-array', ['entity_id' => 'abc'], ['entity_id' => 7]]],
        ]);

        self::assertSame([
            'data' => [
                'items' => [
                    'not-an-array',
                    ['entity_id' => 'abc', 'matching_segments' => 'never shown'],
                    ['entity_id' => 7, 'matching_segments' => 'VIP'],
                ],
            ],
        ], $result);
    }
}
