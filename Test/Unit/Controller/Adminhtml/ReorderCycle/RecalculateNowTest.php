<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Controller\Adminhtml\ReorderCycle;

use Magento\Backend\Model\View\Result\Redirect;
use Ordo\Automation\Controller\Adminhtml\ReorderCycle\RecalculateNow;
use Ordo\Automation\Model\Queue\BackgroundJobPublisher;
use Ordo\Automation\Test\Unit\Controller\AbstractAdminActionTestCase;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;

class RecalculateNowTest extends AbstractAdminActionTestCase
{
    private function expectRedirect(): Redirect
    {
        $redirect = $this->createMock(Redirect::class);
        $redirect->expects(self::once())->method('setPath')->with('ordo/reordercycle/index')->willReturnSelf();
        $this->resultRedirectFactory->method('create')->willReturn($redirect);

        return $redirect;
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testQueuesTheRecalculationInsteadOfRunningIt(): void
    {
        $context = $this->makeContext();
        $redirect = $this->expectRedirect();

        $publisher = $this->createMock(BackgroundJobPublisher::class);
        $publisher->expects(self::once())->method('request')->with('reorder_cycle_recalculation')->willReturn(true);

        $this->messageManager->expects(self::once())->method('addSuccessMessage')->with(self::callback(
            static fn ($message): bool => (string) $message
                === 'Reorder cycle recalculation queued. It runs in the background; the status is shown next to the button.'
        ));
        $this->messageManager->expects(self::never())->method('addNoticeMessage');

        self::assertSame($redirect, (new RecalculateNow($context, $publisher))->execute());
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
                === 'A reorder cycle recalculation is already queued, running or just finished - see the status next to the button.'
        ));
        $this->messageManager->expects(self::never())->method('addSuccessMessage');

        self::assertSame($redirect, (new RecalculateNow($context, $publisher))->execute());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testShowsAnErrorWhenQueueingFails(): void
    {
        $context = $this->makeContext();
        $redirect = $this->expectRedirect();

        $publisher = $this->createStub(BackgroundJobPublisher::class);
        $publisher->method('request')->willThrowException(new \RuntimeException('queue down'));

        $this->messageManager->expects(self::once())->method('addErrorMessage')->with(self::callback(
            static fn ($message): bool => (string) $message === 'Could not queue the reorder cycle recalculation: queue down'
        ));
        $this->messageManager->expects(self::never())->method('addSuccessMessage');

        self::assertSame($redirect, (new RecalculateNow($context, $publisher))->execute());
    }
}
