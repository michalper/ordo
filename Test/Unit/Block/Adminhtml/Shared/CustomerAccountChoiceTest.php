<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Block\Adminhtml\Shared;

use Magento\Backend\Block\Template\Context;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\ObjectManagerInterface;
use Magento\Framework\Registry;
use Magento\Framework\UrlInterface;
use Ordo\Automation\Block\Adminhtml\Shared\CustomerAccountChoice;
use PHPUnit\Framework\TestCase;

class CustomerAccountChoiceTest extends TestCase
{
    protected function setUp(): void
    {
        $objectManager = $this->createStub(ObjectManagerInterface::class);
        $objectManager->method('get')->willReturn($this->createStub(\stdClass::class));
        ObjectManager::setInstance($objectManager);
    }

    protected function tearDown(): void
    {
        ObjectManager::setInstance($this->createStub(ObjectManagerInterface::class));
    }

    public function testLinksToTheSamePageWithThePickedAccount(): void
    {
        $registry = new Registry();
        $registry->register('ordo_gdpr_accounts', [7 => 'Main Website', 42 => 'Outlet']);
        $registry->register('ordo_gdpr_customer_email', 'jan+a@example.com');
        $urlBuilder = $this->createMock(UrlInterface::class);
        $urlBuilder->expects(self::once())->method('getUrl')
            ->with('*/*/index', ['_query' => ['email' => 'jan+a@example.com', 'customer_id' => 42]])
            ->willReturn('https://example.com/picked');

        $block = $this->makeBlock($registry, $urlBuilder, ['registry_prefix' => 'ordo_gdpr']);

        self::assertSame([7 => 'Main Website', 42 => 'Outlet'], $block->getAccounts());
        self::assertSame('https://example.com/picked', $block->getAccountUrl(42));
    }

    public function testNothingToPickFromByDefault(): void
    {
        self::assertSame([], $this->makeBlock(new Registry(), $this->createStub(UrlInterface::class), [])->getAccounts());
    }

    /**
     * @param array<string, mixed> $data
     */
    private function makeBlock(Registry $registry, UrlInterface $urlBuilder, array $data): CustomerAccountChoice
    {
        $context = $this->createStub(Context::class);
        $context->method('getUrlBuilder')->willReturn($urlBuilder);

        return new CustomerAccountChoice($context, $registry, $data);
    }
}
