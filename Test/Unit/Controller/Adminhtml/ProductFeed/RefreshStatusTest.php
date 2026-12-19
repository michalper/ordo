<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Controller\Adminhtml\ProductFeed;

use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Ordo\Automation\Controller\Adminhtml\ProductFeed\RefreshStatus;
use Ordo\Automation\Model\BackgroundJob\BackgroundJobState;
use Ordo\Automation\Test\Unit\Controller\AbstractAdminActionTestCase;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;

class RefreshStatusTest extends AbstractAdminActionTestCase
{
    public function testIsAGetEndpointGatedOnTheProductFeedResource(): void
    {
        self::assertTrue(is_subclass_of(RefreshStatus::class, HttpGetActionInterface::class));
        self::assertSame('Ordo_Automation::product_feed', RefreshStatus::ADMIN_RESOURCE);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testReturnsTheRefreshJobStatus(): void
    {
        $context = $this->makeContext();

        $stored = ['status' => 'running', 'finished_at' => null, 'result' => null];
        $state = $this->createMock(BackgroundJobState::class);
        $state->expects(self::once())->method('getStatus')->with('product_feed_refresh')->willReturn($stored);

        $result = $this->createMock(Json::class);
        $result->expects(self::once())->method('setData')->with($stored)->willReturnSelf();
        $jsonFactory = $this->createStub(JsonFactory::class);
        $jsonFactory->method('create')->willReturn($result);

        self::assertSame($result, (new RefreshStatus($context, $jsonFactory, $state))->execute());
    }
}
