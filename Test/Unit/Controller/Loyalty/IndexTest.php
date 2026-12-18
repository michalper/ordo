<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Controller\Loyalty;

use Magento\Customer\Model\Session as CustomerSession;
use Magento\Customer\Model\Url as CustomerUrl;
use Magento\Framework\App\Action\Context;
use Magento\Framework\Controller\Result\Forward;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\View\Page\Config as PageConfig;
use Magento\Framework\View\Page\Title;
use Magento\Framework\View\Result\Page;
use Ordo\Automation\Controller\Loyalty\Index;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Test\Unit\Controller\AbstractFrontendActionTestCase;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;

class IndexTest extends AbstractFrontendActionTestCase
{
    #[AllowMockObjectsWithoutExpectations]
    public function testThePageIsShownWithItsTitleWhenPointsAreOn(): void
    {
        $title = $this->createMock(Title::class);
        $title->expects(self::once())->method('set')->with('My Points');
        $pageConfig = $this->createStub(PageConfig::class);
        $pageConfig->method('getTitle')->willReturn($title);
        $page = $this->createStub(Page::class);
        $page->method('getConfig')->willReturn($pageConfig);

        $resultFactory = $this->createMock(ResultFactory::class);
        $resultFactory->expects(self::once())->method('create')->with(ResultFactory::TYPE_PAGE)->willReturn($page);

        self::assertSame($page, $this->controller($resultFactory, true)->execute());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testThePageIsNotFoundWhenPointsAreOff(): void
    {
        $forward = $this->createMock(Forward::class);
        $forward->expects(self::once())->method('forward')->with('noroute')->willReturnSelf();

        $resultFactory = $this->createMock(ResultFactory::class);
        $resultFactory->expects(self::once())->method('create')->with(ResultFactory::TYPE_FORWARD)->willReturn($forward);

        self::assertSame($forward, $this->controller($resultFactory, false)->execute());
    }

    private function controller(ResultFactory $resultFactory, bool $enabled): Index
    {
        $this->makeContext();
        $context = $this->createStub(Context::class);
        $context->method('getRequest')->willReturn($this->request);
        $context->method('getMessageManager')->willReturn($this->messageManager);
        $context->method('getResultFactory')->willReturn($resultFactory);

        $config = $this->createStub(Config::class);
        $config->method('isLoyaltyPointsEnabled')->willReturn($enabled);

        return new Index(
            $context,
            $this->createStub(CustomerSession::class),
            $this->createStub(CustomerUrl::class),
            $config
        );
    }
}
