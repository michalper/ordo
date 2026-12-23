<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Controller\Adminhtml\Gdpr;

use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Ordo\Automation\Controller\Adminhtml\Gdpr\NewsletterStatus;
use Ordo\Automation\Model\BackgroundJob\BackgroundJobState;
use Ordo\Automation\Test\Unit\Controller\AbstractAdminActionTestCase;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;

class NewsletterStatusTest extends AbstractAdminActionTestCase
{
    public function testIsAGetEndpointGatedOnTheGdprResource(): void
    {
        self::assertTrue(is_subclass_of(NewsletterStatus::class, HttpGetActionInterface::class));
        self::assertSame('Ordo_Automation::gdpr', NewsletterStatus::ADMIN_RESOURCE);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testReturnsTheJobStatus(): void
    {
        $context = $this->makeContext();

        $stored = ['status' => 'running', 'finished_at' => null, 'result' => null];
        $state = $this->createMock(BackgroundJobState::class);
        $state->expects(self::once())->method('getStatus')->with('newsletter_consent')->willReturn($stored);

        $result = $this->createMock(Json::class);
        $result->expects(self::once())->method('setData')->with($stored)->willReturnSelf();
        $jsonFactory = $this->createStub(JsonFactory::class);
        $jsonFactory->method('create')->willReturn($result);

        self::assertSame($result, (new NewsletterStatus($context, $jsonFactory, $state))->execute());
    }
}
