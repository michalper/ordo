<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Controller\Adminhtml\Segment;

use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Ordo\Automation\Controller\Adminhtml\Segment\AudienceSizeStatus;
use Ordo\Automation\Model\Segment\AudienceSizeRecountState;
use Ordo\Automation\Test\Unit\Controller\AbstractAdminActionTestCase;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;

class AudienceSizeStatusTest extends AbstractAdminActionTestCase
{
    public function testIsGetOnlyBecauseItOnlyReads(): void
    {
        self::assertTrue(is_subclass_of(AudienceSizeStatus::class, HttpGetActionInterface::class));
        self::assertFalse(is_subclass_of(AudienceSizeStatus::class, HttpPostActionInterface::class));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testReturnsTheStoredStatus(): void
    {
        $context = $this->makeContext();
        $this->request->method('getParam')->willReturnMap([['segment_id', null, '9']]);

        $stored = ['status' => 'running', 'size' => 2, 'computed_at' => null];
        $state = $this->createMock(AudienceSizeRecountState::class);
        $state->expects(self::once())->method('getStatus')->with(9)->willReturn($stored);

        $result = $this->createMock(Json::class);
        $result->expects(self::once())->method('setData')->with($stored)->willReturnSelf();
        $result->expects(self::never())->method('setHttpResponseCode');

        self::assertSame($result, (new AudienceSizeStatus($context, $this->makeJsonFactory($result), $state))->execute());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testAnswers404WithoutReadingForAMissingSegmentId(): void
    {
        $context = $this->makeContext();
        $this->request->method('getParam')->willReturnMap([['segment_id', null, '']]);

        $state = $this->createMock(AudienceSizeRecountState::class);
        $state->expects(self::never())->method('getStatus');

        $result = $this->createMock(Json::class);
        $result->expects(self::once())->method('setHttpResponseCode')->with(404)->willReturnSelf();
        $result->expects(self::once())->method('setData')->with(['error' => 'This segment no longer exists.'])->willReturnSelf();

        self::assertSame($result, (new AudienceSizeStatus($context, $this->makeJsonFactory($result), $state))->execute());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testAnswers404ForADeletedSegment(): void
    {
        $context = $this->makeContext();
        $this->request->method('getParam')->willReturnMap([['segment_id', null, '9']]);

        $state = $this->createStub(AudienceSizeRecountState::class);
        $state->method('getStatus')->willReturn(null);

        $result = $this->createMock(Json::class);
        $result->expects(self::once())->method('setHttpResponseCode')->with(404)->willReturnSelf();
        $result->expects(self::once())->method('setData')->with(['error' => 'This segment no longer exists.'])->willReturnSelf();

        self::assertSame($result, (new AudienceSizeStatus($context, $this->makeJsonFactory($result), $state))->execute());
    }

    private function makeJsonFactory(Json $result): JsonFactory
    {
        $factory = $this->createStub(JsonFactory::class);
        $factory->method('create')->willReturn($result);

        return $factory;
    }
}
