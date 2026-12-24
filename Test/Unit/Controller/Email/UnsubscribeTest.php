<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Controller\Email;

use Magento\Framework\App\Action\Context;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\View\Page\Config as PageConfig;
use Magento\Framework\View\Element\Template;
use Magento\Framework\View\Layout;
use Magento\Framework\View\Page\Title;
use Magento\Framework\View\Result\Page;
use Ordo\Automation\Controller\Email\Unsubscribe;
use Ordo\Automation\Model\ConsentChannel;
use Ordo\Automation\Model\ConsentManager;
use Ordo\Automation\Model\Email\GuestUnsubscribe;
use Ordo\Automation\Model\Email\UnsubscribeToken;
use Ordo\Automation\Model\Email\UnsubscribeTokenManager;
use Ordo\Automation\Test\Unit\Controller\AbstractFrontendActionTestCase;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;

class UnsubscribeTest extends AbstractFrontendActionTestCase
{
    private UnsubscribeTokenManager $tokenManager;
    private ConsentManager $consentManager;
    private GuestUnsubscribe&\PHPUnit\Framework\MockObject\MockObject $guestUnsubscribe;
    private Page $resultPage;
    private Template $block;

    protected function setUp(): void
    {
        $this->tokenManager = $this->createMock(UnsubscribeTokenManager::class);
        $this->consentManager = $this->createMock(ConsentManager::class);
        $this->guestUnsubscribe = $this->createMock(GuestUnsubscribe::class);
    }

    private function makeController(): Unsubscribe
    {
        $this->makeContext();

        $title = $this->createMock(Title::class);
        $pageConfig = $this->createStub(PageConfig::class);
        $pageConfig->method('getTitle')->willReturn($title);

        $this->resultPage = $this->createStub(Page::class);
        $this->resultPage->method('getConfig')->willReturn($pageConfig);
        $this->block = $this->createPartialMock(Template::class, []);
        $layout = $this->createStub(Layout::class);
        $layout->method('getBlock')->willReturnMap([['ordo.email.unsubscribe', $this->block]]);
        $this->resultPage->method('getLayout')->willReturn($layout);

        $this->resultFactory = $this->createStub(ResultFactory::class);
        $this->resultFactory->method('create')->willReturn($this->resultPage);

        $context = $this->createStub(Context::class);
        $context->method('getRequest')->willReturn($this->request);
        $context->method('getMessageManager')->willReturn($this->messageManager);
        $context->method('getResultFactory')->willReturn($this->resultFactory);

        return new Unsubscribe($context, $this->tokenManager, $this->consentManager, $this->guestUnsubscribe);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteUnsubscribesTheRightCustomerFromTheRightChannelOnAValidToken(): void
    {
        $controller = $this->makeController();
        $this->request->method('isPost')->willReturn(true);
        $this->request->method('getParam')->willReturnMap([['token', null, '42.email.sig']]);
        $this->tokenManager->expects(self::once())->method('resolve')->with('42.email.sig')
            ->willReturn(new UnsubscribeToken(42, ConsentChannel::Email));

        $this->consentManager->expects(self::once())->method('setConsent')
            ->with(42, ConsentChannel::Email, false, 'unsubscribe_link');
        $this->messageManager->expects(self::once())->method('addSuccessMessage');
        $this->messageManager->expects(self::never())->method('addErrorMessage');

        self::assertSame($this->resultPage, $controller->execute());
        self::assertNull($this->block->getData('token'), 'nothing left to confirm');
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testOpeningTheLinkOnlyAsks(): void
    {
        $controller = $this->makeController();
        $this->request->method('isPost')->willReturn(false);
        $this->request->method('getParam')->willReturnMap([['token', null, '42.email.sig']]);
        $this->tokenManager->method('resolve')->willReturn(new UnsubscribeToken(42, ConsentChannel::Email));

        $this->consentManager->expects(self::never())->method('setConsent');
        $this->messageManager->expects(self::never())->method('addSuccessMessage');
        $this->messageManager->expects(self::never())->method('addErrorMessage');

        self::assertSame($this->resultPage, $controller->execute());
        self::assertSame('42.email.sig', $this->block->getData('token'));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testOpeningAGuestsLinkOnlyAsks(): void
    {
        $controller = $this->makeController();
        $this->request->method('isPost')->willReturn(false);
        $this->request->method('getParam')->willReturnMap([['token', null, 'order-7.sig']]);
        $this->guestUnsubscribe->method('isValid')->willReturnMap([['order-7.sig', true]]);
        $this->guestUnsubscribe->expects(self::never())->method('unsubscribe');
        $this->messageManager->expects(self::never())->method('addErrorMessage');

        $controller->execute();
        self::assertSame('order-7.sig', $this->block->getData('token'));
    }

    #[AllowMockObjectsWithoutExpectations]
    #[DataProvider('guestOutcomes')]
    public function testAGuestUnsubscribesWithTheirOwnLink(bool $orderStillExists): void
    {
        $controller = $this->makeController();
        $this->request->method('isPost')->willReturn(true);
        $this->request->method('getParam')->willReturnMap([['token', null, 'order-7.sig']]);
        $this->guestUnsubscribe->method('isValid')->willReturn(true);
        $this->guestUnsubscribe->expects(self::once())->method('unsubscribe')->with('order-7.sig')
            ->willReturn($orderStillExists);
        $this->consentManager->expects(self::never())->method('setConsent');
        $this->messageManager->expects(self::exactly((int) $orderStillExists))->method('addSuccessMessage');
        $this->messageManager->expects(self::exactly((int) !$orderStillExists))->method('addErrorMessage');

        $controller->execute();
    }

    /**
     * @return array<string, array{bool}>
     */
    public static function guestOutcomes(): array
    {
        return ['order found' => [true], 'order deleted' => [false]];
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteShowsAnErrorAndDoesNotTouchConsentWhenTokenIsForged(): void
    {
        $controller = $this->makeController();
        $this->request->method('getParam')->willReturnMap([['token', null, 'forged.token.value']]);
        $this->tokenManager->method('resolve')->willReturn(null);

        $this->consentManager->expects(self::never())->method('setConsent');
        $this->messageManager->expects(self::once())->method('addErrorMessage');
        $this->messageManager->expects(self::never())->method('addSuccessMessage');

        self::assertSame($this->resultPage, $controller->execute());
        self::assertNull($this->block->getData('token'));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteTreatsAMissingTokenParamAsInvalid(): void
    {
        $controller = $this->makeController();
        $this->request->method('getParam')->willReturnMap([['token', null, null]]);
        $this->tokenManager->expects(self::once())->method('resolve')->with('')->willReturn(null);

        $this->consentManager->expects(self::never())->method('setConsent');
        $this->messageManager->expects(self::once())->method('addErrorMessage');

        self::assertSame($this->resultPage, $controller->execute());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCreateCsrfValidationExceptionReturnsNull(): void
    {
        $controller = $this->makeController();
        self::assertNull($controller->createCsrfValidationException($this->request));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testValidateForCsrfReturnsTrue(): void
    {
        $controller = $this->makeController();
        self::assertTrue($controller->validateForCsrf($this->request));
    }
}
