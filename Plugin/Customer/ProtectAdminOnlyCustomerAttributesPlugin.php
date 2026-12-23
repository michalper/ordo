<?php
declare(strict_types=1);

namespace Ordo\Automation\Plugin\Customer;

use Magento\Authorization\Model\UserContextInterface;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\CustomerInterface;

/**
 * `ordo_credit_limit`/`ordo_order_spend_limit`/`ordo_approval_admin_email` are customer EAV
 * attributes meant to be admin-only (Setup\Patch\AbstractCustomerAttributePatch sets
 * `used_in_forms = ['adminhtml_customer']`), gating Plugin\Quote\BlockOverLimitCheckout and
 * Observer\HoldOrderForApproval - but `used_in_forms` only controls which admin UI FORM renders
 * a field, it is not an ACL and CustomerRepository::save() enforces no allowlist on which
 * custom_attributes an authenticated caller may set. Found during a full-repo security review:
 * Magento core's own self-service `PUT /V1/customers/me` (`resource ref="self"`) would let any
 * logged-in customer set `ordo_credit_limit`/`ordo_order_spend_limit` to 0 and
 * `ordo_approval_admin_email` to '' - both checkout gates treat an empty/zero value as "no
 * limit configured", so either call defeats its own control entirely, with no admin involved.
 *
 * The sales rep attributes are here for the same reason: a customer who set their own rep stopped
 * lead routing from assigning a real one, and the rep digest went to the address they typed.
 *
 * When a customer or a guest makes the call, these attributes keep their stored values. Unsetting
 * them is not possible (CustomerInterface::setCustomAttributes() only adds and replaces). Everyone
 * else may change them: an admin, an integration such as an ERP, a cron job or a CLI import.
 */
class ProtectAdminOnlyCustomerAttributesPlugin
{
    private const array PROTECTED_ATTRIBUTE_CODES = [
        'ordo_credit_limit',
        'ordo_order_spend_limit',
        'ordo_approval_admin_email',
        'ordo_sales_rep_name',
        'ordo_sales_rep_email',
        'ordo_sales_rep_phone',
    ];

    public function __construct(
        private readonly UserContextInterface $userContext
    ) {
    }

    /**
     * @return array{0: CustomerInterface, 1: ?string}
     */
    public function beforeSave(
        CustomerRepositoryInterface $subject,
        CustomerInterface $customer,
        ?string $passwordHash = null
    ): array {
        $selfService = [UserContextInterface::USER_TYPE_CUSTOMER, UserContextInterface::USER_TYPE_GUEST];
        $posted = array_filter(
            self::PROTECTED_ATTRIBUTE_CODES,
            static fn (string $code): bool => $customer->getCustomAttribute($code) !== null
        );
        if ($posted === [] || !in_array((int) $this->userContext->getUserType(), $selfService, true)) {
            return [$customer, $passwordHash];
        }

        $stored = $customer->getId() ? $subject->getById((int) $customer->getId()) : null;
        foreach ($posted as $code) {
            $customer->setCustomAttribute($code, $stored?->getCustomAttribute($code)?->getValue());
        }

        return [$customer, $passwordHash];
    }
}
