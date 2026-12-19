<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Controller\Adminhtml\ProductFeed;

use Magento\Backend\Model\View\Result\Redirect;
use Ordo\Automation\Controller\Adminhtml\ProductFeed\RefreshNow;
use Ordo\Automation\Model\Queue\BackgroundJobPublisher;
use Ordo\Automation\Test\Unit\Controller\AbstractAdminActionTestCase;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;

class RefreshNowTest extends AbstractAdminActionTestCase
{
    private function expectRedirect(): Redirect
    {
        $redirect = $this->createMock(Redirect::class);
        $redirect->expects(self::once())->method('setPath')->with('ordo/productfeed/index')->willReturnSelf();
        $this->resultRedirectFactory->method('create')->willReturn($redirect);

        return $redirect;
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testQueuesTheRefreshInsteadOfRunningIt(): void
    {
        $context = $this->makeContext();
        $redirect = $this->expectRedirect();

        $publisher = $this->createMock(BackgroundJobPublisher::class);
        $publisher->expects(self::once())->method('request')->with('product_feed_refresh')->willReturn(true);

        $this->messageManager->expects(self::once())->method('addSuccessMessage')->with(self::callback(
            static fn ($message): bool => (string) $message
                === 'Product feed refresh queued. It runs in the background; the status is shown next to the button.'
        ));
        $this->messageManager->expects(self::never())->method('addNoticeMessage');

        self::assertSame($redirect, (new RefreshNow($context, $publisher))->execute());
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
                === 'A product feed refresh is already queued, running or just finished - see the status next to the button.'
        ));
        $this->messageManager->expects(self::never())->method('addSuccessMessage');

        self::assertSame($redirect, (new RefreshNow($context, $publisher))->execute());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testShowsAnErrorWhenQueueingFails(): void
    {
        $context = $this->makeContext();
        $redirect = $this->expectRedirect();

        $publisher = $this->createStub(BackgroundJobPublisher::class);
        $publisher->method('request')->willThrowException(new \RuntimeException('queue down'));

        $this->messageManager->expects(self::once())->method('addErrorMessage')->with(self::callback(
            static fn ($message): bool => (string) $message === 'Could not queue the product feed refresh: queue down'
        ));
        $this->messageManager->expects(self::never())->method('addSuccessMessage');

        self::assertSame($redirect, (new RefreshNow($context, $publisher))->execute());
    }
}
