<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Controller\Adminhtml\Segment;

use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Ordo\Automation\Controller\Adminhtml\Segment\AudienceSize;
use Ordo\Automation\Model\ResourceModel\Segment as SegmentResource;
use Ordo\Automation\Model\Segment;
use Ordo\Automation\Model\Segment\SegmentAudienceSizeRecalculator;
use Ordo\Automation\Model\SegmentFactory;
use Ordo\Automation\Test\Unit\Controller\AbstractAdminActionTestCase;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;

class AudienceSizeTest extends AbstractAdminActionTestCase
{
    public function testIsPostOnlyBecauseItStoresTheCount(): void
    {
        self::assertTrue(is_subclass_of(AudienceSize::class, HttpPostActionInterface::class));
        self::assertFalse(is_subclass_of(AudienceSize::class, HttpGetActionInterface::class));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteReturnsZeroForMissingSegmentIdWithoutLoadingOrRecalculating(): void
    {
        $context = $this->makeContext();
        $this->request->method('getParam')->willReturnMap([['segment_id', null, '0']]);

        $segment = $this->createStub(Segment::class);
        $segment->method('getEntityId')->willReturn(null);

        $segmentResource = $this->createMock(SegmentResource::class);
        $segmentResource->expects(self::never())->method('load');

        $recalculator = $this->createMock(SegmentAudienceSizeRecalculator::class);
        $recalculator->expects(self::never())->method('recalculateSegment');

        $this->makeController($context, $this->expectJson(['count' => 0]), $segment, $segmentResource, $recalculator)
            ->execute();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteReturnsZeroForAnUnknownSegmentWithoutRecalculating(): void
    {
        $context = $this->makeContext();
        $this->request->method('getParam')->willReturnMap([['segment_id', null, '1']]);

        $segment = $this->createStub(Segment::class);
        $segment->method('getEntityId')->willReturn(null);

        $segmentResource = $this->createMock(SegmentResource::class);
        $segmentResource->expects(self::once())->method('load')->with($segment, self::identicalTo(1));

        $recalculator = $this->createMock(SegmentAudienceSizeRecalculator::class);
        $recalculator->expects(self::never())->method('recalculateSegment');

        $this->makeController($context, $this->expectJson(['count' => 0]), $segment, $segmentResource, $recalculator)
            ->execute();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteRecalculatesAndStoresTheSegmentAndReturnsItsCount(): void
    {
        $context = $this->makeContext();
        $this->request->method('getParam')->willReturnMap([['segment_id', null, '7']]);

        $segment = $this->createStub(Segment::class);
        $segment->method('getEntityId')->willReturn(7);

        $segmentResource = $this->createMock(SegmentResource::class);
        $segmentResource->expects(self::once())->method('load')->with($segment, self::identicalTo(7));

        $recalculator = $this->createMock(SegmentAudienceSizeRecalculator::class);
        $recalculator->expects(self::once())->method('recalculateSegment')->with($segment)->willReturn(3);

        $this->makeController($context, $this->expectJson(['count' => 3]), $segment, $segmentResource, $recalculator)
            ->execute();
    }

    /**
     * @param array<string, int> $expectedData
     */
    private function expectJson(array $expectedData): JsonFactory
    {
        $result = $this->createMock(Json::class);
        $result->expects(self::once())->method('setData')->with($expectedData)->willReturnSelf();

        $resultJsonFactory = $this->createStub(JsonFactory::class);
        $resultJsonFactory->method('create')->willReturn($result);

        return $resultJsonFactory;
    }

    private function makeController(
        \Magento\Backend\App\Action\Context $context,
        JsonFactory $resultJsonFactory,
        Segment $segment,
        SegmentResource $segmentResource,
        SegmentAudienceSizeRecalculator $recalculator
    ): AudienceSize {
        $segmentFactory = $this->createStub(SegmentFactory::class);
        $segmentFactory->method('create')->willReturn($segment);

        return new AudienceSize($context, $resultJsonFactory, $segmentFactory, $segmentResource, $recalculator);
    }
}
