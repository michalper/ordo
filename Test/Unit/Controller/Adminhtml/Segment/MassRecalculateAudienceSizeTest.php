<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Controller\Adminhtml\Segment;

use Magento\Backend\Model\View\Result\Redirect;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Ui\Component\MassAction\Filter;
use Ordo\Automation\Controller\Adminhtml\Segment\MassRecalculateAudienceSize;
use Ordo\Automation\Model\ResourceModel\Segment\Collection as SegmentCollection;
use Ordo\Automation\Model\ResourceModel\Segment\CollectionFactory as SegmentCollectionFactory;
use Ordo\Automation\Model\Segment;
use Ordo\Automation\Model\Segment\SegmentAudienceSizeRecalculator;
use Ordo\Automation\Test\Unit\Controller\AbstractAdminActionTestCase;
use Ordo\Automation\Test\Unit\Controller\MakesRealCollectionTrait;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;

class MassRecalculateAudienceSizeTest extends AbstractAdminActionTestCase
{
    use MakesRealCollectionTrait;

    public function testIsPostOnly(): void
    {
        self::assertTrue(is_subclass_of(MassRecalculateAudienceSize::class, HttpPostActionInterface::class));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteRecalculatesEverySelectedSegmentAndReportsHowMany(): void
    {
        $context = $this->makeContext();
        $redirect = $this->createMock(Redirect::class);
        $redirect->expects(self::once())->method('setPath')->with('*/*/')->willReturnSelf();
        $this->resultRedirectFactory->method('create')->willReturn($redirect);

        $segmentA = $this->createStub(Segment::class);
        $segmentA->method('getId')->willReturn(1);
        $segmentB = $this->createStub(Segment::class);
        $segmentB->method('getId')->willReturn(2);

        $collection = $this->makeRealCollection(SegmentCollection::class, 'ordo_segment');
        $collection->addItem($segmentA);
        $collection->addItem($segmentB);

        $segmentCollection = $this->createStub(SegmentCollection::class);
        $segmentCollectionFactory = $this->createStub(SegmentCollectionFactory::class);
        $segmentCollectionFactory->method('create')->willReturn($segmentCollection);

        $filter = $this->createMock(Filter::class);
        $filter->expects(self::once())->method('getCollection')->with($segmentCollection)->willReturn($collection);

        $recalculated = [];
        $recalculator = $this->createMock(SegmentAudienceSizeRecalculator::class);
        $recalculator->expects(self::exactly(2))->method('recalculateSegment')->willReturnCallback(
            static function (Segment $segment) use (&$recalculated): int {
                $recalculated[] = $segment;

                return 5;
            }
        );

        $this->messageManager->expects(self::once())->method('addSuccessMessage')
            ->with(__('A total of %1 segment(s) have had their audience size recalculated.', 2));

        $controller = new MassRecalculateAudienceSize($context, $filter, $segmentCollectionFactory, $recalculator);
        $controller->execute();

        self::assertSame([$segmentA, $segmentB], $recalculated);
    }
}
