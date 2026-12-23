<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Plugin\Customer;

use Magento\Authorization\Model\UserContextInterface;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Framework\Api\AttributeInterface;
use Ordo\Automation\Plugin\Customer\ProtectAdminOnlyCustomerAttributesPlugin;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class ProtectAdminOnlyCustomerAttributesPluginTest extends TestCase
{
    /**
     * @param array<string, mixed> $attributes
     */
    private function customer(?int $id, array $attributes): CustomerInterface&MockObject
    {
        $customer = $this->createMock(CustomerInterface::class);
        $customer->method('getId')->willReturn($id);
        $customer->method('getCustomAttribute')->willReturnCallback(
            function (string $code) use ($attributes): ?AttributeInterface {
                if (!array_key_exists($code, $attributes)) {
                    return null;
                }
                $attribute = $this->createStub(AttributeInterface::class);
                $attribute->method('getValue')->willReturn($attributes[$code]);

                return $attribute;
            }
        );

        return $customer;
    }

    private function plugin(?int $userType): ProtectAdminOnlyCustomerAttributesPlugin
    {
        $userContext = $this->createStub(UserContextInterface::class);
        $userContext->method('getUserType')->willReturn($userType);

        return new ProtectAdminOnlyCustomerAttributesPlugin($userContext);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testACustomerKeepsTheStoredValues(): void
    {
        $posted = $this->customer(7, [
            'ordo_credit_limit' => '987654',
            'ordo_order_spend_limit' => '0',
            'ordo_approval_admin_email' => 'me@example.com',
            'ordo_sales_rep_name' => 'Me',
            'ordo_sales_rep_email' => 'me@example.com',
            'ordo_sales_rep_phone' => '123',
            'some_other_attribute' => 'kept',
        ]);
        $set = [];
        $posted->expects(self::exactly(6))->method('setCustomAttribute')->willReturnCallback(
            static function (string $code, mixed $value) use (&$set, $posted): CustomerInterface {
                $set[$code] = $value;

                return $posted;
            }
        );
        $repository = $this->createMock(CustomerRepositoryInterface::class);
        $repository->expects(self::once())->method('getById')->with(7)->willReturn(
            $this->customer(7, [
                'ordo_credit_limit' => '100',
                'ordo_order_spend_limit' => '50',
                'ordo_sales_rep_email' => 'rep@example.com',
            ])
        );

        $result = $this->plugin(UserContextInterface::USER_TYPE_CUSTOMER)->beforeSave($repository, $posted, 'hash');

        self::assertSame([$posted, 'hash'], $result);
        self::assertSame([
            'ordo_credit_limit' => '100',
            'ordo_order_spend_limit' => '50',
            'ordo_approval_admin_email' => null,
            'ordo_sales_rep_name' => null,
            'ordo_sales_rep_email' => 'rep@example.com',
            'ordo_sales_rep_phone' => null,
        ], $set);
    }

    public function testAGuestCannotRegisterWithALimit(): void
    {
        $posted = $this->customer(null, ['ordo_credit_limit' => '987654']);
        $posted->expects(self::once())->method('setCustomAttribute')->with('ordo_credit_limit', null);
        $repository = $this->createMock(CustomerRepositoryInterface::class);
        $repository->expects(self::never())->method('getById');

        $this->plugin(UserContextInterface::USER_TYPE_GUEST)->beforeSave($repository, $posted);
    }

    public function testACustomerSaveWithoutTheseAttributesIsLeftAlone(): void
    {
        $posted = $this->customer(7, ['some_other_attribute' => 'kept']);
        $posted->expects(self::never())->method('setCustomAttribute');
        $repository = $this->createMock(CustomerRepositoryInterface::class);
        $repository->expects(self::never())->method('getById');

        self::assertSame(
            [$posted, null],
            $this->plugin(UserContextInterface::USER_TYPE_CUSTOMER)->beforeSave($repository, $posted)
        );
    }

    /**
     * @return array<string, array{int|null}>
     */
    public static function trustedCallers(): array
    {
        return [
            'admin' => [UserContextInterface::USER_TYPE_ADMIN],
            'integration' => [UserContextInterface::USER_TYPE_INTEGRATION],
            'cron or command line' => [null],
        ];
    }

    #[DataProvider('trustedCallers')]
    public function testEveryoneElseMayChangeThem(?int $userType): void
    {
        $posted = $this->customer(7, ['ordo_credit_limit' => '500']);
        $posted->expects(self::never())->method('setCustomAttribute');

        $this->plugin($userType)->beforeSave($this->createStub(CustomerRepositoryInterface::class), $posted);
    }
}
