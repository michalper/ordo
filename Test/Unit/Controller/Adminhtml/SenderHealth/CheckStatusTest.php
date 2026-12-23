<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Controller\Adminhtml\SenderHealth;

use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Ordo\Automation\Controller\Adminhtml\SenderHealth\CheckStatus;
use Ordo\Automation\Model\BackgroundJob\BackgroundJobState;
use Ordo\Automation\Test\Unit\Controller\AbstractAdminActionTestCase;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;

class CheckStatusTest extends AbstractAdminActionTestCase
{
    public function testIsAGetEndpointGatedOnTheMessageLogResource(): void
    {
        self::assertTrue(is_subclass_of(CheckStatus::class, HttpGetActionInterface::class));
        self::assertSame('Ordo_Automation::message_log', CheckStatus::ADMIN_RESOURCE);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testReturnsTheJobStatus(): void
    {
        $context = $this->makeContext();

        $stored = ['status' => 'running', 'finished_at' => null, 'result' => null];
        $state = $this->createMock(BackgroundJobState::class);
        $state->expects(self::once())->method('getStatus')->with('sender_health')->willReturn($stored);

        $result = $this->createMock(Json::class);
        $result->expects(self::once())->method('setData')->with($stored)->willReturnSelf();
        $jsonFactory = $this->createStub(JsonFactory::class);
        $jsonFactory->method('create')->willReturn($result);

        self::assertSame($result, (new CheckStatus($context, $jsonFactory, $state))->execute());
    }
}
