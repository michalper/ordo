<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Controller\Adminhtml\Segment;

use Magento\Backend\Model\View\Result\Redirect;
use Ordo\Automation\Controller\Adminhtml\Segment\Save;
use Ordo\Automation\Model\Queue\SegmentAudienceSizePublisher;
use Ordo\Automation\Model\Segment;
use Ordo\Automation\Model\Segment\SegmentSaveProcessor;
use Ordo\Automation\Test\Unit\Controller\AbstractAdminActionTestCase;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use Psr\Log\LoggerInterface;

class SaveTest extends AbstractAdminActionTestCase
{
    private SegmentSaveProcessor $saveProcessor;
    private SegmentAudienceSizePublisher $publisher;
    private LoggerInterface $logger;

    protected function setUp(): void
    {
        $this->saveProcessor = $this->createMock(SegmentSaveProcessor::class);
        $this->publisher = $this->createMock(SegmentAudienceSizePublisher::class);
        $this->logger = $this->createMock(LoggerInterface::class);
    }

    private function makeController(): Save
    {
        return new Save(
            $this->makeContext(),
            $this->saveProcessor,
            $this->publisher,
            $this->logger
        );
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteRedirectsImmediatelyWhenNoPostData(): void
    {
        $controller = $this->makeController();
        $this->request->method('getPostValue')->willReturn(null);

        $redirect = $this->createMock(Redirect::class);
        $redirect->method('setPath')->willReturnSelf();
        $this->resultRedirectFactory->method('create')->willReturn($redirect);

        $this->saveProcessor->expects(self::never())->method('process');

        self::assertSame($redirect, $controller->execute());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteSavesNewSegmentAndRedirectsToGrid(): void
    {
        $controller = $this->makeController();
        $postData = [
            'entity_id' => 0,
            'name' => 'VIP customers',
            'enabled' => '1',
            'conditions' => ['conditions' => [['type' => 'lifetime_spend', 'params_json' => '{"min":"500"}']]],
        ];
        $this->request->method('getPostValue')->willReturn($postData);
        $this->request->method('getParam')->willReturnMap([['back', null]]);

        $segment = $this->createMock(Segment::class);
        $segment->method('getEntityId')->willReturn(7);
        $this->saveProcessor->expects(self::once())->method('process')->with($postData)->willReturn($segment);
        $this->publisher->expects(self::once())->method('request')->with(7)->willReturn(true);
        $this->logger->expects(self::never())->method('error');

        $this->messageManager->expects(self::once())->method('addSuccessMessage');

        $redirect = $this->createMock(Redirect::class);
        $redirect->method('setPath')->willReturnSelf();
        $this->resultRedirectFactory->method('create')->willReturn($redirect);

        self::assertSame($redirect, $controller->execute());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteRedirectsToEditWhenBackParamSet(): void
    {
        $controller = $this->makeController();
        $postData = ['name' => 'VIP customers'];
        $this->request->method('getPostValue')->willReturn($postData);
        $this->request->method('getParam')->willReturnMap([['back', '1']]);

        $segment = $this->createMock(Segment::class);
        $segment->method('getEntityId')->willReturn(7);
        $this->saveProcessor->method('process')->willReturnMap([[$postData, $segment]]);

        $redirect = $this->createMock(Redirect::class);
        $redirect->method('setPath')->willReturnSelf();
        $this->resultRedirectFactory->method('create')->willReturn($redirect);

        self::assertSame($redirect, $controller->execute());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteRedirectsToEditWithErrorWhenSaveThrows(): void
    {
        $controller = $this->makeController();
        $this->request->method('getPostValue')->willReturn(['entity_id' => 3, 'name' => 'VIP customers']);

        $this->saveProcessor->method('process')->willThrowException(new \RuntimeException('db down'));
        $this->publisher->expects(self::never())->method('request');

        $this->messageManager->expects(self::once())->method('addErrorMessage');

        $redirect = $this->createMock(Redirect::class);
        $redirect->method('setPath')->willReturnSelf();
        $this->resultRedirectFactory->method('create')->willReturn($redirect);

        self::assertSame($redirect, $controller->execute());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testASegmentIsSavedEvenWhenItsCountCannotBeQueued(): void
    {
        $controller = $this->makeController();
        $this->request->method('getPostValue')->willReturn(['name' => 'VIP customers']);
        $segment = $this->createStub(Segment::class);
        $segment->method('getEntityId')->willReturn(7);
        $this->saveProcessor->method('process')->willReturn($segment);
        $this->publisher->method('request')->willThrowException(new \RuntimeException('queue down'));

        $this->logger->expects(self::once())->method('error')->with(
            'Ordo_Automation: could not queue the count of saved segment #7: queue down'
        );
        $this->messageManager->expects(self::once())->method('addSuccessMessage');
        $this->messageManager->expects(self::never())->method('addErrorMessage');

        $redirect = $this->createStub(Redirect::class);
        $redirect->method('setPath')->willReturnSelf();
        $this->resultRedirectFactory->method('create')->willReturn($redirect);

        self::assertSame($redirect, $controller->execute());
    }
}
