<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\GraphQl;

use Magento\Authorization\Model\UserContextInterface;
use Magento\Framework\GraphQl\Exception\GraphQlAuthorizationException;
use Magento\Framework\GraphQl\Query\Resolver\ContextInterface as BaseContextInterface;
use Magento\GraphQl\Model\Query\ContextInterface;
use Ordo\Automation\Model\GraphQl\CustomerIdResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CustomerIdResolverTest extends TestCase
{
    public function testResolvesNullWhenContextIsNotTheCustomerAwareSubtype(): void
    {
        // Fails closed (guest) for an unexpected context type, same posture as an unknown
        // condition/action type elsewhere in this module - never a type Magento's real GraphQL
        // dispatch would actually pass, but the base interface's own resolve() signature doesn't
        // guarantee it statically.
        $context = $this->createStub(BaseContextInterface::class);

        self::assertNull((new CustomerIdResolver())->resolveCustomerId($context));
    }

    public function testResolvesNullForGuest(): void
    {
        $context = $this->createStub(ContextInterface::class);
        $context->method('getUserId')->willReturn(0);
        $context->method('getUserType')->willReturn(UserContextInterface::USER_TYPE_CUSTOMER);

        self::assertNull((new CustomerIdResolver())->resolveCustomerId($context));
    }

    public function testResolvesNullWhenUserIdIsNull(): void
    {
        $context = $this->createStub(ContextInterface::class);
        $context->method('getUserId')->willReturn(null);
        $context->method('getUserType')->willReturn(UserContextInterface::USER_TYPE_CUSTOMER);

        self::assertNull((new CustomerIdResolver())->resolveCustomerId($context));
    }

    public function testResolvesRealCustomerId(): void
    {
        $context = $this->createStub(ContextInterface::class);
        $context->method('getUserId')->willReturn(42);
        $context->method('getUserType')->willReturn(UserContextInterface::USER_TYPE_CUSTOMER);

        self::assertSame(42, (new CustomerIdResolver())->resolveCustomerId($context));
    }

    /**
     * Regression for a full-repo /simplify finding: ConsentPreferences/CreditLimit/SetConsent/
     * SetConsentTopic each used to repeat this exact "resolveCustomerId() === null -> throw"
     * guard themselves. Now a single throwing call here.
     */
    public function testRequireCustomerIdThrowsAuthorizationExceptionForGuest(): void
    {
        $context = $this->createStub(ContextInterface::class);
        $context->method('getUserId')->willReturn(0);
        $context->method('getUserType')->willReturn(UserContextInterface::USER_TYPE_CUSTOMER);

        $this->expectException(GraphQlAuthorizationException::class);

        (new CustomerIdResolver())->requireCustomerId($context);
    }

    public function testRequireCustomerIdReturnsRealCustomerId(): void
    {
        $context = $this->createStub(ContextInterface::class);
        $context->method('getUserId')->willReturn(42);
        $context->method('getUserType')->willReturn(UserContextInterface::USER_TYPE_CUSTOMER);

        self::assertSame(42, (new CustomerIdResolver())->requireCustomerId($context));
    }

    /**
     * An admin or integration token carries its own user id, not a customer's - it must never be
     * read as the customer who happens to share that number.
     */
    #[DataProvider('nonCustomerUserTypeProvider')]
    public function testResolvesNullForANonCustomerToken(int $userType): void
    {
        $context = $this->createStub(ContextInterface::class);
        $context->method('getUserId')->willReturn(6);
        $context->method('getUserType')->willReturn($userType);

        self::assertNull((new CustomerIdResolver())->resolveCustomerId($context));
    }

    /**
     * @return array<string, array{int}>
     */
    public static function nonCustomerUserTypeProvider(): array
    {
        return [
            'admin' => [UserContextInterface::USER_TYPE_ADMIN],
            'integration' => [UserContextInterface::USER_TYPE_INTEGRATION],
            'guest' => [UserContextInterface::USER_TYPE_GUEST],
        ];
    }
}
