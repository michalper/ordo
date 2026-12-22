<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Campaign\Action;

use Ordo\Automation\Api\Campaign\ActionInterface;

/**
 * An action that can run for many customers in a few statements. Optional: a bulk caller runs
 * every other action one customer at a time through execute().
 */
interface BulkActionInterface extends ActionInterface
{
    /**
     * Same effect as execute() for each customer. Must be safe to run again for a customer who
     * already had it applied: a failure part-way is retried for the whole set.
     *
     * @param int[] $customerIds
     * @param array<string, mixed> $params
     */
    public function executeForCustomers(array $customerIds, array $params): void;
}
