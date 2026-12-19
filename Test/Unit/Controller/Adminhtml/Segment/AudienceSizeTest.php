<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Controller\Adminhtml\Segment;

use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Ordo\Automation\Controller\Adminhtml\Segment\AudienceSize;
use Ordo\Automation\Model\Queue\SegmentAudienceSizePublisher;
use Ordo\Automation\Model\Segment\AudienceSizeRecountState;
use Ordo\Automation\Test\Unit\Controller\AbstractAdminActionTestCase;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;

class AudienceSizeTest extends AbstractAdminActionTestCase
{
    public function testIsPostOnlyBecauseItChangesTheSegmentState(): void
    {
        self::assertTrue(is_subclass_of(AudienceSize::class, HttpPostActionInterface::class));
        self::assertFalse(is_subclass_of(AudienceSize::class, HttpGetActionInterface::class));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testAnswersQueuedWithoutReadingTheRowWhenThisClickQueuedTheRecount(): void
    {
        $context = $this->makeContext();
        $this->request->method('getParam')->willReturnMap([['segment_id', null, '7']]);

        $publisher = $this->createMock(SegmentAudienceSizePublisher::class);
        $publisher->expects(self::once())->method('request')->with(7)->willReturn(true);
        $state = $this->createMock(AudienceSizeRecountState::class);
        $state->expects(self::never())->method('getStatus');

        $result = $this->createMock(Json::class);
        $result->expects(self::once())->method('setData')->with(['status' => 'queued'])->willReturnSelf();
        $result->expects(self::never())->method('setHttpResponseCode');

        $controller = new AudienceSize($context, $this->makeJsonFactory($result), $publisher, $state);
        self::assertSame($result, $controller->execute());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testAnswersTheStoredStatusWhenNothingWasQueued(): void
    {
        $context = $this->makeContext();
        $this->request->method('getParam')->willReturnMap([['segment_id', null, '7']]);

        $publisher = $this->createStub(SegmentAudienceSizePublisher::class);
        $publisher->method('request')->willReturn(false);
        $stored = ['status' => 'idle', 'size' => 4, 'computed_at' => '2026-01-01 00:00:00'];
        $state = $this->createMock(AudienceSizeRecountState::class);
        $state->expects(self::once())->method('getStatus')->with(7)->willReturn($stored);

        $result = $this->createMock(Json::class);
        $result->expects(self::once())->method('setData')->with($stored)->willReturnSelf();
        $result->expects(self::never())->method('setHttpResponseCode');

        $controller = new AudienceSize($context, $this->makeJsonFactory($result), $publisher, $state);
        self::assertSame($result, $controller->execute());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testAnswers404ForAMissingSegmentId(): void
    {
        $context = $this->makeContext();
        $this->request->method('getParam')->willReturnMap([['segment_id', null, '0']]);

        $publisher = $this->createMock(SegmentAudienceSizePublisher::class);
        $publisher->expects(self::never())->method('request');
        $state = $this->createMock(AudienceSizeRecountState::class);
        $state->expects(self::never())->method('getStatus');

        $result = $this->createMock(Json::class);
        $result->expects(self::once())->method('setHttpResponseCode')->with(404)->willReturnSelf();
        $result->expects(self::once())->method('setData')->with(['error' => 'This segment no longer exists.'])->willReturnSelf();

        $controller = new AudienceSize($context, $this->makeJsonFactory($result), $publisher, $state);
        self::assertSame($result, $controller->execute());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testAnswers404ForADeletedSegment(): void
    {
        $context = $this->makeContext();
        $this->request->method('getParam')->willReturnMap([['segment_id', null, '7']]);

        $publisher = $this->createStub(SegmentAudienceSizePublisher::class);
        $publisher->method('request')->willReturn(false);
        $state = $this->createStub(AudienceSizeRecountState::class);
        $state->method('getStatus')->willReturn(null);

        $result = $this->createMock(Json::class);
        $result->expects(self::once())->method('setHttpResponseCode')->with(404)->willReturnSelf();
        $result->expects(self::once())->method('setData')->with(['error' => 'This segment no longer exists.'])->willReturnSelf();

        $controller = new AudienceSize($context, $this->makeJsonFactory($result), $publisher, $state);
        self::assertSame($result, $controller->execute());
    }

    private function makeJsonFactory(Json $result): JsonFactory
    {
        $factory = $this->createStub(JsonFactory::class);
        $factory->method('create')->willReturn($result);

        return $factory;
    }
}
