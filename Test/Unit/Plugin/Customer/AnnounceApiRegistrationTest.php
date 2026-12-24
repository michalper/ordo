<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Plugin\Customer;

use Magento\Authorization\Model\UserContextInterface;
use Magento\Customer\Api\AccountManagementInterface;
use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Framework\Event\ManagerInterface;
use Ordo\Automation\Plugin\Customer\AnnounceApiRegistration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class AnnounceApiRegistrationTest extends TestCase
{
    /**
     * @return array<string, array{int|null, int}>
     */
    public static function callers(): array
    {
        return [
            'a guest over GraphQL' => [null, 1],
            'a guest over REST' => [UserContextInterface::USER_TYPE_GUEST, 1],
            'another system' => [UserContextInterface::USER_TYPE_INTEGRATION, 0],
            'an admin' => [UserContextInterface::USER_TYPE_ADMIN, 0],
        ];
    }

    #[DataProvider('callers')]
    public function testOnlyCustomersWhoSignUpThemselvesAreAnnounced(?int $userType, int $times): void
    {
        $customer = $this->createStub(CustomerInterface::class);
        $userContext = $this->createStub(UserContextInterface::class);
        $userContext->method('getUserType')->willReturn($userType);
        $eventManager = $this->createMock(ManagerInterface::class);
        $eventManager->expects(self::exactly($times))->method('dispatch')
            ->with('ordo_customer_registered_over_api', ['customer' => $customer]);

        self::assertSame(
            $customer,
            (new AnnounceApiRegistration($userContext, $eventManager))
                ->afterCreateAccount($this->createStub(AccountManagementInterface::class), $customer)
        );
    }
}
