<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Controller\Adminhtml\ReorderCycle;

use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Ordo\Automation\Controller\Adminhtml\ReorderCycle\RecalculateStatus;
use Ordo\Automation\Model\BackgroundJob\BackgroundJobState;
use Ordo\Automation\Test\Unit\Controller\AbstractAdminActionTestCase;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;

class RecalculateStatusTest extends AbstractAdminActionTestCase
{
    public function testIsAGetEndpointGatedOnTheReorderCycleResource(): void
    {
        self::assertTrue(is_subclass_of(RecalculateStatus::class, HttpGetActionInterface::class));
        self::assertSame('Ordo_Automation::reorder_cycle', RecalculateStatus::ADMIN_RESOURCE);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testReturnsTheRecalculationJobStatus(): void
    {
        $context = $this->makeContext();

        $stored = ['status' => 'running', 'finished_at' => null, 'result' => null];
        $state = $this->createMock(BackgroundJobState::class);
        $state->expects(self::once())->method('getStatus')->with('reorder_cycle_recalculation')->willReturn($stored);

        $result = $this->createMock(Json::class);
        $result->expects(self::once())->method('setData')->with($stored)->willReturnSelf();
        $jsonFactory = $this->createStub(JsonFactory::class);
        $jsonFactory->method('create')->willReturn($result);

        self::assertSame($result, (new RecalculateStatus($context, $jsonFactory, $state))->execute());
    }
}
