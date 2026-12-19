<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Controller\Adminhtml\Segment;

use Magento\Backend\Model\View\Result\Redirect;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Ui\Component\MassAction\Filter;
use Ordo\Automation\Controller\Adminhtml\Segment\MassRecalculateAudienceSize;
use Ordo\Automation\Model\Queue\SegmentAudienceSizePublisher;
use Ordo\Automation\Model\ResourceModel\Segment\Collection as SegmentCollection;
use Ordo\Automation\Model\ResourceModel\Segment\CollectionFactory as SegmentCollectionFactory;
use Ordo\Automation\Test\Unit\Controller\AbstractAdminActionTestCase;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;

class MassRecalculateAudienceSizeTest extends AbstractAdminActionTestCase
{
    public function testIsPostOnly(): void
    {
        self::assertTrue(is_subclass_of(MassRecalculateAudienceSize::class, HttpPostActionInterface::class));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testQueuesEverySelectedSegmentAndReportsQueuedAndSkipped(): void
    {
        $context = $this->makeContext();
        $redirect = $this->createMock(Redirect::class);
        $redirect->expects(self::once())->method('setPath')->with('*/*/')->willReturnSelf();
        $this->resultRedirectFactory->method('create')->willReturn($redirect);

        $segmentCollection = $this->createStub(SegmentCollection::class);
        $segmentCollectionFactory = $this->createStub(SegmentCollectionFactory::class);
        $segmentCollectionFactory->method('create')->willReturn($segmentCollection);

        $selected = $this->createMock(SegmentCollection::class);
        $selected->expects(self::once())->method('getAllIds')->willReturn(['1', '2', '3']);
        $filter = $this->createMock(Filter::class);
        $filter->expects(self::once())->method('getCollection')->with($segmentCollection)->willReturn($selected);

        $requested = [];
        $publisher = $this->createMock(SegmentAudienceSizePublisher::class);
        $publisher->expects(self::exactly(3))->method('request')->willReturnCallback(
            static function (int $segmentId) use (&$requested): bool {
                $requested[] = $segmentId;

                return $segmentId !== 2;
            }
        );

        $this->messageManager->expects(self::once())->method('addSuccessMessage')->with(self::callback(
            static fn (\Magento\Framework\Phrase $phrase): bool => $phrase->render()
                === '2 segment(s) queued for audience size recalculation, 1 skipped (already up to date or in progress).'
        ));

        $controller = new MassRecalculateAudienceSize($context, $filter, $segmentCollectionFactory, $publisher);
        self::assertSame($redirect, $controller->execute());
        self::assertSame([1, 2, 3], $requested);
    }
}
