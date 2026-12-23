<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\ScoreRule;

use Magento\Customer\Api\Data\CustomerInterface;

/**
 * Reads one customer field by its attribute code, as text; null when the customer has no value.
 *
 * Magento keeps its built-in fields (name, VAT number, date of birth, ...) out of
 * getCustomAttribute(): asked for "taxvat" it answers null even when the customer has one. They have
 * to be read through their own getters; only attributes added on top are custom attributes.
 */
class CustomerFieldReader
{
    public function read(CustomerInterface $customer, string $attributeCode): ?string
    {
        $value = match ($attributeCode) {
            'group_id' => $customer->getGroupId(),
            'website_id' => $customer->getWebsiteId(),
            'store_id' => $customer->getStoreId(),
            'email' => $customer->getEmail(),
            'prefix' => $customer->getPrefix(),
            'firstname' => $customer->getFirstname(),
            'middlename' => $customer->getMiddlename(),
            'lastname' => $customer->getLastname(),
            'suffix' => $customer->getSuffix(),
            'dob' => $customer->getDob(),
            'gender' => $customer->getGender(),
            'taxvat' => $customer->getTaxvat(),
            'created_at' => $customer->getCreatedAt(),
            'updated_at' => $customer->getUpdatedAt(),
            'created_in' => $customer->getCreatedIn(),
            'confirmation' => $customer->getConfirmation(),
            'default_billing' => $customer->getDefaultBilling(),
            'default_shipping' => $customer->getDefaultShipping(),
            'disable_auto_group_change' => $customer->getDisableAutoGroupChange(),
            default => $customer->getCustomAttribute($attributeCode)?->getValue(),
        };

        return is_scalar($value) ? (string) $value : null;
    }
}
