<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Controller\Adminhtml\PriceWatch;

use Magento\Backend\Model\View\Result\Redirect;
use Ordo\Automation\Controller\Adminhtml\PriceWatch\MassDelete;
use Ordo\Automation\Model\MassAction\SelectedGridRowsDeleter;
use Ordo\Automation\Model\ResourceModel\PriceWatch\PriceWatchSubscription as PriceWatchSubscriptionResource;
use Ordo\Automation\Test\Unit\Controller\AbstractAdminActionTestCase;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;

class MassDeleteTest extends AbstractAdminActionTestCase
{
    private function expectRedirectToGrid(): Redirect
    {
        $redirect = $this->createMock(Redirect::class);
        $redirect->expects(self::once())->method('setPath')->with('*/*/')->willReturnSelf();
        $this->resultRedirectFactory->method('create')->willReturn($redirect);

        return $redirect;
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testDeletesTheSelectedRowsByIdAndReportsHowMany(): void
    {
        $context = $this->makeContext();
        $redirect = $this->expectRedirectToGrid();
        $resource = $this->createStub(PriceWatchSubscriptionResource::class);

        $deleter = $this->createMock(SelectedGridRowsDeleter::class);
        $deleter->expects(self::once())->method('delete')->with($resource)->willReturn(7);

        $this->messageManager->expects(self::once())->method('addSuccessMessage')->with(self::callback(
            static fn ($message): bool => (string) $message === 'A total of 7 price watch subscription(s) have been deleted.'
        ));
        $this->messageManager->expects(self::never())->method('addErrorMessage');

        self::assertSame($redirect, (new MassDelete($context, $deleter, $resource))->execute());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testShowsWhyNothingWasDeleted(): void
    {
        $context = $this->makeContext();
        $redirect = $this->expectRedirectToGrid();

        $deleter = $this->createStub(SelectedGridRowsDeleter::class);
        $deleter->method('delete')->willThrowException(new \RuntimeException('An item needs to be selected.'));

        $this->messageManager->expects(self::once())->method('addErrorMessage')->with(self::callback(
            static fn ($message): bool => (string) $message === 'Could not delete the selected rows: An item needs to be selected.'
        ));
        $this->messageManager->expects(self::never())->method('addSuccessMessage');

        self::assertSame(
            $redirect,
            (new MassDelete($context, $deleter, $this->createStub(PriceWatchSubscriptionResource::class)))->execute()
        );
    }
}
