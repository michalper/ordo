<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Campaign\Condition;

use Magento\Customer\Model\Customer\Attribute\Source\GroupSourceLoggedInOnlyInterface;
use Magento\Framework\App\ResourceConnection;
use Ordo\Automation\Api\Campaign\BulkResolvableConditionInterface;
use Ordo\Automation\Api\Campaign\ConditionInterface;
use Ordo\Automation\Model\Campaign\OptionSourceFlattener;

/**
 * Params: {"group_id": "2"}. Context must include "customer_id" (int). Matches a customer whose
 * Magento customer group (customer_entity.group_id - a plain flat column, no EAV walk) is the
 * selected one, e.g. "Wholesale" vs "Retailer" for a B2B/B2C store.
 *
 * One group per condition, picked from a dropdown of the store's real groups (same select
 * widget LoyaltyTierAtLeast uses) - "any of several groups" is the existing "any" condition
 * logic over several of these, so no new multi-value field type is needed. The guest group
 * ("NOT LOGGED IN") is not offered: a customer record never belongs to it.
 */
class CustomerGroupIs implements ConditionInterface, BulkResolvableConditionInterface
{
    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly GroupSourceLoggedInOnlyInterface $groupOptions
    ) {
    }

    public function isSatisfied(array $context, array $params): bool
    {
        $customerId = $context['customer_id'] ?? null;
        $customerId = is_numeric($customerId) ? (int) $customerId : 0;
        $groupId = $this->readGroupId($params);

        if ($customerId <= 0 || $groupId === null) {
            return false;
        }

        $connection = $this->resourceConnection->getConnection();
        $customerGroupId = $connection->fetchOne(
            $connection->select()
                ->from($this->resourceConnection->getTableName('customer_entity'), 'group_id')
                ->where('entity_id = ?', $customerId)
        );

        // No row → fetchOne() returns false, cast to 0, which never equals a valid ($groupId > 0) id.
        return (int) $customerGroupId === $groupId;
    }

    public function resolveCustomerIds(array $params): array
    {
        $groupId = $this->readGroupId($params);
        if ($groupId === null) {
            return [];
        }

        $connection = $this->resourceConnection->getConnection();
        $rows = $connection->fetchCol(
            $connection->select()
                ->from($this->resourceConnection->getTableName('customer_entity'), 'entity_id')
                ->where('group_id = ?', $groupId)
        );

        $customerIds = [];
        foreach ($rows as $customerId) {
            if (is_numeric($customerId)) {
                $customerIds[] = (int) $customerId;
            }
        }

        return $customerIds;
    }

    /**
     * @param array<string, mixed> $params
     */
    private function readGroupId(array $params): ?int
    {
        $raw = $params['group_id'] ?? null;
        if (!is_numeric($raw) || (int) $raw <= 0) {
            return null;
        }

        return (int) $raw;
    }

    public function getParamFields(): array
    {
        return [
            [
                'name' => 'group_id',
                'label' => (string) __('Customer group'),
                'options' => OptionSourceFlattener::toMap($this->groupOptions),
            ],
        ];
    }
}
