<?php
declare(strict_types=1);

namespace Ordo\Automation\Plugin\Customer;

use Magento\Authorization\Model\UserContextInterface;
use Magento\Customer\Api\AccountManagementInterface;
use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Framework\Event\ManagerInterface;

/**
 * Magento announces a new account (customer_register_success) only from its own sign-up page. In a
 * shop with a separate storefront customers sign up over GraphQL or REST instead. Registered in
 * those areas only.
 *
 * Accounts created with an admin's or an integration's token are left out: those come from other
 * systems, and copying a customer base into the shop must not welcome everyone in it. See ADR 0170.
 */
class AnnounceApiRegistration
{
    public const string EVENT = 'ordo_customer_registered_over_api';

    public function __construct(
        private readonly UserContextInterface $userContext,
        private readonly ManagerInterface $eventManager
    ) {
    }

    public function afterCreateAccount(
        AccountManagementInterface $subject,
        CustomerInterface $result
    ): CustomerInterface {
        // GraphQL has no user type for a guest, REST has one.
        $userType = (int) $this->userContext->getUserType();
        if ($userType === 0 || $userType === UserContextInterface::USER_TYPE_GUEST) {
            $this->eventManager->dispatch(self::EVENT, ['customer' => $result]);
        }

        return $result;
    }
}
