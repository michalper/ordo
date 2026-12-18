<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model;

use Magento\Authorization\Model\UserContextInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Ordo\Automation\Model\CreditLimitCalculator;
use Ordo\Automation\Model\CreditLimitManagement;
use Ordo\Automation\Model\CreditLimitStatus;
use Ordo\Automation\Model\CreditLimitStatusFactory;
use Ordo\Automation\Model\UserContextCustomerIdResolver;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

class CreditLimitManagementTest extends TestCase
{
    private CreditLimitCalculator $calculator;
    private UserContextInterface $userContext;
    private CreditLimitManagement $management;

    protected function setUp(): void
    {
        $this->calculator = $this->createMock(CreditLimitCalculator::class);
        $statusFactory = $this->createStub(CreditLimitStatusFactory::class);
        $statusFactory->method('create')->willReturnCallback(fn () => new CreditLimitStatus());
        $this->userContext = $this->createStub(UserContextInterface::class);

        $this->management = new CreditLimitManagement(
            $this->calculator,
            $statusFactory,
            $this->userContext,
            new UserContextCustomerIdResolver()
        );
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetMyStatusUsesAuthenticatedCustomerId(): void
    {
        $this->userContext->method('getUserId')->willReturn(7);
        $this->userContext->method('getUserType')->willReturn(UserContextInterface::USER_TYPE_CUSTOMER);
        $this->calculator->method('getCreditLimit')->willReturnMap([[7, 1000.0]]);
        $this->calculator->method('getUsedCredit')->willReturnMap([[7, 300.0]]);
        $this->calculator->method('getUtilizationPercent')->willReturnMap([[7, 30.0]]);

        $status = $this->management->getMyStatus();

        self::assertSame(1000.0, $status->getCreditLimit());
        self::assertSame(300.0, $status->getUsedCredit());
        self::assertSame(700.0, $status->getAvailableCredit());
        self::assertSame(30.0, $status->getUtilizationPercent());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetMyStatusThrowsWhenNoAuthenticatedCustomer(): void
    {
        $this->userContext->method('getUserId')->willReturn(null);

        $this->expectException(NoSuchEntityException::class);
        $this->management->getMyStatus();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetMyStatusThrowsForGuestCustomerIdZero(): void
    {
        // UserContextInterface::getUserId() returns 0, not null, for a GraphQL guest.
        $this->userContext->method('getUserId')->willReturn(0);

        $this->calculator->expects(self::never())->method('getCreditLimit');
        $this->expectException(NoSuchEntityException::class);
        $this->management->getMyStatus();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetStatusForCustomerAvailableCreditCanBeNegative(): void
    {
        $this->calculator->method('getCreditLimit')->willReturnMap([[9, 500.0]]);
        $this->calculator->method('getUsedCredit')->willReturnMap([[9, 750.0]]);
        $this->calculator->method('getUtilizationPercent')->willReturnMap([[9, 150.0]]);

        $status = $this->management->getStatusForCustomer(9);

        self::assertSame(-250.0, $status->getAvailableCredit());
        self::assertSame(150.0, $status->getUtilizationPercent());
    }
}
