<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Controller\Adminhtml\Rfm;

use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\View\Result\Redirect;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Phrase;
use Ordo\Automation\Controller\Adminhtml\Rfm\MassDelete;
use Ordo\Automation\Model\MassAction\SelectedGridRowsDeleter;
use Ordo\Automation\Model\Rfm\RfmCalculator;
use Ordo\Automation\Test\Unit\Controller\AbstractAdminActionTestCase;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;

#[AllowMockObjectsWithoutExpectations]
class MassDeleteTest extends AbstractAdminActionTestCase
{
    public function testExecuteResetsCachedScoreForEverySelectedCustomer(): void
    {
        $context = $this->makeContext();
        $rows = $this->createStub(SelectedGridRowsDeleter::class);
        $rows->method('getSelectedIds')->willReturn([5, 9]);
        $calculator = $this->createMock(RfmCalculator::class);
        $calculator->expects(self::once())->method('resetScoresForCustomers')->with([5, 9]);

        $message = null;
        $this->messageManager->expects(self::once())->method('addSuccessMessage')->willReturnCallback(
            function (mixed $text) use (&$message) {
                $message = $text;

                return $this->messageManager;
            }
        );
        $this->messageManager->expects(self::never())->method('addErrorMessage');

        $this->executeAndAssertRedirect($context, $rows, $calculator);

        self::assertInstanceOf(Phrase::class, $message);
        self::assertSame([2], $message->getArguments());
    }

    public function testExecuteShowsAnErrorAndResetsNothingWhenNothingWasSelected(): void
    {
        $context = $this->makeContext();
        $rows = $this->createStub(SelectedGridRowsDeleter::class);
        $rows->method('getSelectedIds')->willThrowException(new LocalizedException(__('An item needs to be selected.')));
        $calculator = $this->createMock(RfmCalculator::class);
        $calculator->expects(self::never())->method('resetScoresForCustomers');

        $this->messageManager->expects(self::once())->method('addErrorMessage')
            ->with('An item needs to be selected.');
        $this->messageManager->expects(self::never())->method('addSuccessMessage');

        $this->executeAndAssertRedirect($context, $rows, $calculator);
    }

    private function executeAndAssertRedirect(
        Context $context,
        SelectedGridRowsDeleter $rows,
        RfmCalculator $calculator
    ): void {
        $redirect = $this->createMock(Redirect::class);
        $redirect->expects(self::once())->method('setPath')->with('*/*/')->willReturnSelf();
        $this->resultRedirectFactory->method('create')->willReturn($redirect);

        self::assertSame($redirect, (new MassDelete($context, $rows, $calculator))->execute());
    }
}
