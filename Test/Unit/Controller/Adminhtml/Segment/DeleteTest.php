<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Controller\Adminhtml\Segment;

use Magento\Backend\Model\View\Result\Redirect;
use Ordo\Automation\Controller\Adminhtml\Segment\Delete;
use Ordo\Automation\Model\Segment;
use Ordo\Automation\Model\Segment\SegmentDeleter;
use Ordo\Automation\Model\SegmentFactory;
use Ordo\Automation\Model\ResourceModel\Segment as SegmentResource;
use Ordo\Automation\Test\Unit\Controller\AbstractAdminActionTestCase;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;

class DeleteTest extends AbstractAdminActionTestCase
{
    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteRedirectsWithErrorWhenEntityIdMissing(): void
    {
        $context = $this->makeContext();
        $this->request->method('getParam')->willReturnMap([['entity_id', null]]);

        $redirect = $this->createMock(Redirect::class);
        $redirect->method('setPath')->willReturnSelf();
        $this->resultRedirectFactory->method('create')->willReturn($redirect);

        $this->messageManager->expects(self::once())->method('addErrorMessage');

        $segmentFactory = $this->createMock(SegmentFactory::class);
        $segmentFactory->expects(self::never())->method('create');
        $segmentResource = $this->createStub(SegmentResource::class);

        $controller = new Delete($context, $segmentFactory, $segmentResource, $this->createStub(SegmentDeleter::class));
        self::assertSame($redirect, $controller->execute());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteDeletesAndRedirectsOnSuccess(): void
    {
        $context = $this->makeContext();
        $this->request->method('getParam')->willReturnMap([['entity_id', 5]]);

        $redirect = $this->createMock(Redirect::class);
        $redirect->method('setPath')->willReturnSelf();
        $this->resultRedirectFactory->method('create')->willReturn($redirect);

        $this->messageManager->expects(self::once())->method('addSuccessMessage');

        $segment = $this->createStub(Segment::class);
        $segmentFactory = $this->createMock(SegmentFactory::class);
        $segmentFactory->method('create')->willReturn($segment);

        $segmentResource = $this->createMock(SegmentResource::class);
        $segmentResource->expects(self::once())->method('load')->with($segment, 5);
        $segmentDeleter = $this->createMock(SegmentDeleter::class);
        $segmentDeleter->expects(self::once())->method('delete')->with(self::identicalTo($segment));

        $controller = new Delete($context, $segmentFactory, $segmentResource, $segmentDeleter);
        self::assertSame($redirect, $controller->execute());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteRedirectsWithErrorWhenDeleteThrows(): void
    {
        $context = $this->makeContext();
        $this->request->method('getParam')->willReturnMap([['entity_id', 5]]);

        $redirect = $this->createMock(Redirect::class);
        $redirect->method('setPath')->willReturnSelf();
        $this->resultRedirectFactory->method('create')->willReturn($redirect);

        $this->messageManager->expects(self::once())->method('addErrorMessage');

        $segment = $this->createStub(Segment::class);
        $segmentFactory = $this->createMock(SegmentFactory::class);
        $segmentFactory->method('create')->willReturn($segment);

        $segmentDeleter = $this->createStub(SegmentDeleter::class);
        $segmentDeleter->method('delete')->willThrowException(new \RuntimeException('locked'));

        $controller = new Delete(
            $context,
            $segmentFactory,
            $this->createStub(SegmentResource::class),
            $segmentDeleter
        );
        self::assertSame($redirect, $controller->execute());
    }
}
