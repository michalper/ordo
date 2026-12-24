<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Cron;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;
use Ordo\Automation\Model\WebsiteDefaultStores;

/**
 * Limits a reminder cron's query to customers of a group of store views (see StoreSettingGroups),
 * for reminders about a customer rather than about an order or cart with a store view of its own.
 */
class CustomerStoreFilter
{
    private const int CHUNK_SIZE = 5000;

    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly WebsiteDefaultStores $websiteDefaultStores
    ) {
    }

    /**
     * @param string $customerIdColumn trusted column name, e.g. "l.customer_id"
     * @param list<int>|null $storeIds null for every store view: the query stays as it is
     */
    public function apply(Select $select, string $customerIdColumn, ?array $storeIds): void
    {
        if ($storeIds === null) {
            return;
        }

        $select->where($this->condition($customerIdColumn, $storeIds));
    }

    /**
     * @param string $customerIdColumn trusted column name, e.g. "l.customer_id"
     * @param list<int> $storeIds
     */
    public function condition(string $customerIdColumn, array $storeIds): string
    {
        $customers = $this->resourceConnection->getConnection()->select()
            ->from($this->resourceConnection->getTableName('customer_entity'), ['entity_id'])
            ->where($this->storeCondition($storeIds));

        return $customerIdColumn . ' IN (' . $customers->assemble() . ')';
    }

    /**
     * The same limit for a list of customers that was not read with a query of its own.
     *
     * @param int[] $customerIds
     * @param list<int>|null $storeIds null for every store view: the list stays as it is
     * @return int[]
     */
    public function keep(array $customerIds, ?array $storeIds): array
    {
        if ($storeIds === null) {
            return $customerIds;
        }

        $connection = $this->resourceConnection->getConnection();
        $kept = [];
        foreach (array_chunk($customerIds, self::CHUNK_SIZE) as $chunk) {
            $select = $connection->select()
                ->from($this->resourceConnection->getTableName('customer_entity'), ['entity_id'])
                ->where($this->storeCondition($storeIds))
                ->where('entity_id IN (?)', $chunk);
            /** @var array<int, int|string> $ids */
            $ids = $connection->fetchCol($select);
            $kept[] = array_map(static fn (int|string $id): int => (int) $id, $ids);
        }

        return array_merge(...$kept);
    }

    /**
     * A customer with store 0 counts as one of the default store view of their website, see
     * WebsiteDefaultStores.
     *
     * @param list<int> $storeIds
     */
    private function storeCondition(array $storeIds): string
    {
        $condition = 'store_id IN (' . implode(', ', $storeIds) . ')';
        $websiteIds = array_keys(array_intersect($this->websiteDefaultStores->getStoreIds(), $storeIds));

        return $websiteIds === []
            ? $condition
            : $condition . ' OR (store_id = 0 AND website_id IN (' . implode(', ', $websiteIds) . '))';
    }
}
