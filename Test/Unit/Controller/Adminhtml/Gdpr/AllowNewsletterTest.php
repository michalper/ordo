<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Controller\Adminhtml\Gdpr;

use Magento\Backend\Model\View\Result\Redirect;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Ordo\Automation\Controller\Adminhtml\Gdpr\AllowNewsletter;
use Ordo\Automation\Model\Queue\BackgroundJobPublisher;
use Ordo\Automation\Test\Unit\Controller\AbstractAdminActionTestCase;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;

class AllowNewsletterTest extends AbstractAdminActionTestCase
{
    private function expectRedirect(): Redirect
    {
        $redirect = $this->createMock(Redirect::class);
        $redirect->expects(self::once())->method('setPath')->with('ordo/gdpr/index')->willReturnSelf();
        $this->resultRedirectFactory->method('create')->willReturn($redirect);

        return $redirect;
    }

    public function testIsAPostEndpointGatedOnTheGdprResource(): void
    {
        self::assertTrue(is_subclass_of(AllowNewsletter::class, HttpPostActionInterface::class));
        self::assertSame('Ordo_Automation::gdpr', AllowNewsletter::ADMIN_RESOURCE);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testQueuesTheJobInsteadOfRunningIt(): void
    {
        $context = $this->makeContext();
        $redirect = $this->expectRedirect();

        $publisher = $this->createMock(BackgroundJobPublisher::class);
        $publisher->expects(self::once())->method('request')->with('newsletter_consent')->willReturn(true);

        $this->messageManager->expects(self::once())->method('addSuccessMessage')->with(self::callback(
            static fn ($message): bool => (string) $message
                === 'Started. It runs in the background; the status is shown next to the button.'
        ));
        $this->messageManager->expects(self::never())->method('addNoticeMessage');

        self::assertSame($redirect, (new AllowNewsletter($context, $publisher))->execute());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testSaysSoWhenARunIsAlreadyQueuedRunningOrJustFinished(): void
    {
        $context = $this->makeContext();
        $redirect = $this->expectRedirect();

        $publisher = $this->createStub(BackgroundJobPublisher::class);
        $publisher->method('request')->willReturn(false);

        $this->messageManager->expects(self::once())->method('addNoticeMessage')->with(self::callback(
            static fn ($message): bool => (string) $message
                === 'This is already running or has just finished - see the status next to the button.'
        ));
        $this->messageManager->expects(self::never())->method('addSuccessMessage');

        self::assertSame($redirect, (new AllowNewsletter($context, $publisher))->execute());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testShowsAnErrorWhenQueueingFails(): void
    {
        $context = $this->makeContext();
        $redirect = $this->expectRedirect();

        $publisher = $this->createStub(BackgroundJobPublisher::class);
        $publisher->method('request')->willThrowException(new \RuntimeException('queue down'));

        $this->messageManager->expects(self::once())->method('addErrorMessage')->with(self::callback(
            static fn ($message): bool => (string) $message === 'Could not start: queue down'
        ));
        $this->messageManager->expects(self::never())->method('addSuccessMessage');

        self::assertSame($redirect, (new AllowNewsletter($context, $publisher))->execute());
    }
}
