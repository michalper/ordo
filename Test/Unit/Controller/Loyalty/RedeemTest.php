<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Controller\Loyalty;

use Magento\Customer\Model\Session as CustomerSession;
use Magento\Customer\Model\Url as CustomerUrl;
use Magento\Framework\App\Action\Context;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Exception\LocalizedException;
use Ordo\Automation\Controller\Loyalty\Redeem;
use Ordo\Automation\Model\LoyaltyPointsManager;
use Ordo\Automation\Test\Unit\Controller\AbstractFrontendActionTestCase;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;

class RedeemTest extends AbstractFrontendActionTestCase
{
    private Redirect $redirect;

    #[AllowMockObjectsWithoutExpectations]
    public function testARedemptionShowsTheCouponCodeAndReturnsToThePage(): void
    {
        $manager = $this->createMock(LoyaltyPointsManager::class);
        $manager->expects(self::once())->method('redeem')->with(240)->willReturn('LOYALTY-J6Z8VNENBG');
        $controller = $this->controller($manager);

        $this->messageManager->expects(self::once())->method('addSuccessMessage')
            ->with(__('Your coupon code is %1. Enter it in your cart to use it.', 'LOYALTY-J6Z8VNENBG'));
        $this->messageManager->expects(self::never())->method('addErrorMessage');
        self::assertSame($this->redirect, $controller->execute());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testNotEnoughPointsIsAnErrorMessage(): void
    {
        $manager = $this->createStub(LoyaltyPointsManager::class);
        $manager->method('redeem')->willThrowException(new LocalizedException(__('Not enough points to redeem.')));
        $controller = $this->controller($manager);

        $this->messageManager->expects(self::never())->method('addSuccessMessage');
        $this->messageManager->expects(self::once())->method('addErrorMessage')->with('Not enough points to redeem.');

        self::assertSame($this->redirect, $controller->execute());
    }

    private function controller(LoyaltyPointsManager $manager): Redeem
    {
        $session = $this->createStub(CustomerSession::class);
        $session->method('getCustomerId')->willReturn('240');

        $this->makeContext();
        $this->redirect = $this->createMock(Redirect::class);
        $this->redirect->expects(self::once())->method('setPath')->with('ordo/loyalty/index')->willReturnSelf();
        $resultFactory = $this->createStub(ResultFactory::class);
        $resultFactory->method('create')->willReturn($this->redirect);
        $context = $this->createStub(Context::class);
        $context->method('getRequest')->willReturn($this->request);
        $context->method('getMessageManager')->willReturn($this->messageManager);
        $context->method('getResultFactory')->willReturn($resultFactory);

        return new Redeem($context, $session, $this->createStub(CustomerUrl::class), $manager);
    }
}
