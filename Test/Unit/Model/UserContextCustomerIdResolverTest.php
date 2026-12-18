<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model;

use Magento\Authorization\Model\UserContextInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Ordo\Automation\Model\UserContextCustomerIdResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class UserContextCustomerIdResolverTest extends TestCase
{
    public function testReturnsTheAuthenticatedCustomerId(): void
    {
        $userContext = $this->createStub(UserContextInterface::class);
        $userContext->method('getUserId')->willReturn(42);
        $userContext->method('getUserType')->willReturn(UserContextInterface::USER_TYPE_CUSTOMER);

        self::assertSame(42, (new UserContextCustomerIdResolver())->requireCustomerId($userContext));
    }

    public function testThrowsWhenUnauthenticated(): void
    {
        $userContext = $this->createStub(UserContextInterface::class);
        $userContext->method('getUserId')->willReturn(null);
        $userContext->method('getUserType')->willReturn(UserContextInterface::USER_TYPE_CUSTOMER);

        $this->expectException(NoSuchEntityException::class);

        (new UserContextCustomerIdResolver())->requireCustomerId($userContext);
    }

    /**
     * Regression: confirmed live against a real GraphQL request - UserContextInterface returns 0
     * for a guest, not null.
     */
    public function testThrowsWhenUserContextReturnsZero(): void
    {
        $userContext = $this->createStub(UserContextInterface::class);
        $userContext->method('getUserId')->willReturn(0);
        $userContext->method('getUserType')->willReturn(UserContextInterface::USER_TYPE_CUSTOMER);

        $this->expectException(NoSuchEntityException::class);

        (new UserContextCustomerIdResolver())->requireCustomerId($userContext);
    }

    /**
     * An admin or integration token carries its own user id, not a customer's - it must never be
     * read as the customer who happens to share that number.
     */
    #[DataProvider('nonCustomerUserTypeProvider')]
    public function testThrowsForANonCustomerToken(int $userType): void
    {
        $userContext = $this->createStub(UserContextInterface::class);
        $userContext->method('getUserId')->willReturn(6);
        $userContext->method('getUserType')->willReturn($userType);

        $this->expectException(NoSuchEntityException::class);

        (new UserContextCustomerIdResolver())->requireCustomerId($userContext);
    }

    /**
     * @return array<string, array{int}>
     */
    public static function nonCustomerUserTypeProvider(): array
    {
        return [
            'admin' => [UserContextInterface::USER_TYPE_ADMIN],
            'integration' => [UserContextInterface::USER_TYPE_INTEGRATION],
        ];
    }
}
