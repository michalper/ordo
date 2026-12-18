<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\GraphQl\Resolver;

use Magento\Authorization\Model\UserContextInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\GraphQl\Config\Element\Field;
use Magento\Framework\GraphQl\Exception\GraphQlAuthorizationException;
use Magento\Framework\GraphQl\Exception\GraphQlNoSuchEntityException;
use Magento\Framework\GraphQl\Schema\Type\ResolveInfo;
use Magento\GraphQl\Model\Query\ContextInterface;
use Ordo\Automation\Api\LoyaltyWalletPassManagementInterface;
use Ordo\Automation\Model\GraphQl\CustomerIdResolver;
use Ordo\Automation\Model\GraphQl\Resolver\GoogleWalletPass;
use PHPUnit\Framework\TestCase;

class GoogleWalletPassTest extends TestCase
{
    public function testACustomerGetsTheSaveUrl(): void
    {
        $service = $this->createStub(LoyaltyWalletPassManagementInterface::class);
        $service->method('getMyGoogleWalletSaveUrl')->willReturn('https://pay.google.com/gp/v/save/jwt');

        self::assertSame(
            ['ok' => true, 'saveUrl' => 'https://pay.google.com/gp/v/save/jwt'],
            $this->resolve($service, UserContextInterface::USER_TYPE_CUSTOMER)
        );
    }

    public function testAFeatureThatIsOffOrNotConfiguredIsOkFalseWithTheReason(): void
    {
        $service = $this->createStub(LoyaltyWalletPassManagementInterface::class);
        $service->method('getMyGoogleWalletSaveUrl')
            ->willThrowException(new LocalizedException(__('Google Wallet is not fully configured.')));

        self::assertSame(
            ['ok' => false, 'reason' => 'Google Wallet is not fully configured.'],
            $this->resolve($service, UserContextInterface::USER_TYPE_CUSTOMER)
        );
    }

    public function testAMissingCustomerIsAGraphQlNotFound(): void
    {
        $service = $this->createStub(LoyaltyWalletPassManagementInterface::class);
        $service->method('getMyGoogleWalletSaveUrl')->willThrowException(new NoSuchEntityException(__('gone')));

        $this->expectException(GraphQlNoSuchEntityException::class);
        $this->resolve($service, UserContextInterface::USER_TYPE_CUSTOMER);
    }

    public function testAnAdminTokenIsNotACustomer(): void
    {
        $service = $this->createMock(LoyaltyWalletPassManagementInterface::class);
        $service->expects(self::never())->method('getMyGoogleWalletSaveUrl');

        $this->expectException(GraphQlAuthorizationException::class);
        $this->resolve($service, UserContextInterface::USER_TYPE_ADMIN);
    }

    private function resolve(LoyaltyWalletPassManagementInterface $service, int $userType): mixed
    {
        $context = $this->createStub(ContextInterface::class);
        $context->method('getUserId')->willReturn(21);
        $context->method('getUserType')->willReturn($userType);

        return (new GoogleWalletPass(new CustomerIdResolver(), $service))->resolve(
            $this->createStub(Field::class),
            $context,
            $this->createStub(ResolveInfo::class)
        );
    }
}
