<?php

declare(strict_types=1);

namespace Ordo\Automation\Controller\Adminhtml;

use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Framework\Api\SearchCriteriaBuilderFactory;
use Magento\Framework\Registry;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Shared "resolve a customer by email, register its id/email onto the page's Registry under
 * this feature's own key prefix" - Customer360\Index and Gdpr\Index each had this byte-for-byte
 * duplicated (differing only in which registry keys), both being a search-by-email admin tool
 * used one customer at a time, not a bulk grid.
 *
 * Looks on every website: with customer accounts per website, Magento's own lookup by email only
 * finds an account of the default one. The same email may then have several accounts, and these
 * pages erase data, so the admin picks one - nothing is chosen for them.
 */
class CustomerLookupByEmailRegistrar
{
    public function __construct(
        private readonly CustomerRepositoryInterface $customerRepository,
        private readonly SearchCriteriaBuilderFactory $searchCriteriaBuilderFactory,
        private readonly StoreManagerInterface $storeManager,
        private readonly Registry $registry
    ) {
    }

    /**
     * Registers the customer, or the list of accounts to pick from when the email has several and
     * $customerId is none of them.
     *
     * @param string $email already known non-blank by the caller - this class doesn't decide
     *   whether a blank email is worth reporting, only whether a given one resolves.
     * @param int $customerId the account picked from that list, 0 when none was
     * @return bool false when no customer matches $email, so the caller can decide how to report
     *   that (e.g. an admin messageManager error).
     */
    public function resolveAndRegister(string $email, string $registryKeyPrefix, int $customerId = 0): bool
    {
        $customers = $this->customersByEmail($email);
        if ($customers === []) {
            return false;
        }

        $customer = count($customers) === 1 ? reset($customers) : $customers[$customerId] ?? null;
        $this->registry->register($registryKeyPrefix . '_customer_email', $customer?->getEmail() ?? $email);
        if ($customer === null) {
            $this->registry->register($registryKeyPrefix . '_accounts', array_map($this->websiteName(...), $customers));

            return true;
        }

        $this->registry->register($registryKeyPrefix . '_customer_id', (int) $customer->getId());

        return true;
    }

    /**
     * @return array<int, CustomerInterface>
     */
    private function customersByEmail(string $email): array
    {
        $criteria = $this->searchCriteriaBuilderFactory->create()->addFilter('email', $email)->create();
        $customers = [];
        foreach ($this->customerRepository->getList($criteria)->getItems() as $customer) {
            $customers[(int) $customer->getId()] = $customer;
        }

        return $customers;
    }

    private function websiteName(CustomerInterface $customer): string
    {
        return (string) $this->storeManager->getWebsite((int) $customer->getWebsiteId())->getName();
    }
}
