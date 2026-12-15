<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\Campaign\Action;

use Ordo\Automation\Model\Campaign\Action\RemoveTag;
use Ordo\Automation\Model\CustomerTagManager;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

class RemoveTagTest extends TestCase
{
    private CustomerTagManager&\PHPUnit\Framework\MockObject\MockObject $customerTagManager;
    private RemoveTag $action;

    protected function setUp(): void
    {
        $this->customerTagManager = $this->createMock(CustomerTagManager::class);
        $this->action = new RemoveTag($this->customerTagManager);
    }

    public function testRemovesEveryConfiguredTagFromTheCustomerInContext(): void
    {
        $this->customerTagManager->expects(self::once())->method('removeTags')->with(42, ['vip', 'loyal']);

        $context = ['customer_id' => 42];
        $this->action->execute($context, ['tags' => ['vip', 'loyal']]);
    }

    public function testTagsAreTrimmedAndEmptyOnesSkipped(): void
    {
        $this->customerTagManager->expects(self::once())->method('removeTags')->with(42, ['vip']);

        $context = ['customer_id' => 42];
        $this->action->execute($context, ['tags' => [' vip ', '', '  ']]);
    }

    public function testDoesNothingWhenContextIsMissingCustomerId(): void
    {
        $this->customerTagManager->expects(self::never())->method('removeTags');

        $context = [];
        $this->action->execute($context, ['tags' => ['vip']]);
    }

    public function testDoesNothingWhenParamsIsMissingTags(): void
    {
        $this->customerTagManager->expects(self::never())->method('removeTags');

        $context = ['customer_id' => 42];
        $this->action->execute($context, []);
    }

    public function testDoesNothingWhenEveryTagIsBlankAfterTrimming(): void
    {
        $this->customerTagManager->expects(self::never())->method('removeTags');

        $context = ['customer_id' => 42];
        $this->action->execute($context, ['tags' => ['', '  ']]);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetParamFieldsListsTags(): void
    {
        self::assertSame(['tags'], array_column($this->action->getParamFields(), 'name'));
    }
}
