<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Email;

use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\OrderFactory;
use Magento\Sales\Model\ResourceModel\Order as OrderResource;
use Ordo\Automation\Model\CustomerStoreResolver;

/**
 * Finds the person behind a campaign email.
 *
 * A guest order whose address belongs to an account is answered as that customer: they may have
 * withdrawn consent there, or registered while the email was waiting for its turn.
 */
class EmailRecipientResolver
{
    public function __construct(
        private readonly CustomerRepositoryInterface $customerRepository,
        private readonly CustomerStoreResolver $customerStoreResolver,
        private readonly OrderFactory $orderFactory,
        private readonly OrderResource $orderResource
    ) {
    }

    public function forCustomer(int $customerId): ?EmailRecipient
    {
        try {
            return $this->customer($this->customerRepository->getById($customerId), $customerId);
        } catch (\Throwable) {
            return null;
        }
    }

    public function forGuestOrder(int $orderId): ?EmailRecipient
    {
        // Not the order repository: a queue consumer lives long, and the repository would keep
        // answering with the order as it was before it got a customer.
        $order = $this->orderFactory->create();
        $this->orderResource->load($order, $orderId);
        $email = (string) $order->getCustomerEmail();
        if ($email === '') {
            return null;
        }

        if ($order->getCustomerId()) {
            return $this->forCustomer((int) $order->getCustomerId());
        }

        try {
            $customer = $this->customerRepository->get($email, (int) $order->getStore()->getWebsiteId());

            return $this->customer($customer, (int) $customer->getId());
        } catch (NoSuchEntityException) {
            return new EmailRecipient(
                null,
                $email,
                $this->guestName($order),
                (int) $order->getStoreId(),
                $orderId
            );
        }
    }

    private function customer(CustomerInterface $customer, int $customerId): EmailRecipient
    {
        // The customer's own store view, not default scope - campaign emails go out from the queue
        // consumer/cron, so a store view that switched email off would otherwise still be sent to.
        return new EmailRecipient(
            $customerId,
            (string) $customer->getEmail(),
            (string) $customer->getFirstname(),
            $this->customerStoreResolver->resolveStoreId($customer)
        );
    }

    private function guestName(Order $order): string
    {
        return (string) ($order->getCustomerFirstname() ?: $order->getBillingAddress()?->getFirstname());
    }
}
