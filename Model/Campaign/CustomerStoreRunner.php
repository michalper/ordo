<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Campaign;

use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Framework\App\Area;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Model\App\Emulation;
use Ordo\Automation\Model\CustomerStoreResolver;

/**
 * Runs a piece of a campaign in the customer's own store view. Campaigns run in the queue consumer
 * and in cron, where the current store is always the default one, so product links, prices and names
 * would come from there for customers of every other store.
 */
class CustomerStoreRunner
{
    public function __construct(
        private readonly CustomerRepositoryInterface $customerRepository,
        private readonly CustomerStoreResolver $customerStoreResolver,
        private readonly Emulation $emulation
    ) {
    }

    /**
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    public function run(int $customerId, callable $callback): mixed
    {
        $storeId = $this->storeId($customerId);
        // 0 is the admin store, which customers created over the API can have: its links lead to the panel.
        if ($storeId === null || $storeId === 0) {
            return $callback();
        }

        $this->emulation->startEnvironmentEmulation($storeId, Area::AREA_FRONTEND, true);
        try {
            return $callback();
        } finally {
            $this->emulation->stopEnvironmentEmulation();
        }
    }

    private function storeId(int $customerId): ?int
    {
        if ($customerId <= 0) {
            return null;
        }

        try {
            return $this->customerStoreResolver->resolveStoreId($this->customerRepository->getById($customerId));
        } catch (NoSuchEntityException) {
            return null;
        }
    }
}
