<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Email;

/**
 * Who a campaign email goes to: a customer, or (without a customerId) the guest who placed orderId.
 */
class EmailRecipient
{
    public function __construct(
        public readonly ?int $customerId,
        public readonly string $email,
        public readonly string $name,
        public readonly ?int $storeId,
        public readonly int $orderId = 0
    ) {
    }
}
