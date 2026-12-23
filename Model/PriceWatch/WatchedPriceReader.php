<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\PriceWatch;

use Magento\Catalog\Model\Indexer\Product\Price\PriceTableResolver;
use Magento\Customer\Model\Group;
use Magento\Customer\Model\Indexer\CustomerGroupDimensionProvider;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Indexer\DimensionFactory;
use Magento\Store\Model\Indexer\WebsiteDimensionProvider;
use Magento\Store\Model\StoreManagerInterface;

/**
 * The price each watcher pays, from Magento's price index: it already includes special prices,
 * group prices and catalog price rules, and it can be read for many watchers at once.
 *
 * A customer pays the price of their own group and website. A guest's store is not stored with the
 * watch, so a guest gets the "not logged in" price of the default store's website.
 */
class WatchedPriceReader
{
    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly PriceTableResolver $priceTableResolver,
        private readonly DimensionFactory $dimensionFactory,
        private readonly StoreManagerInterface $storeManager
    ) {
    }

    /**
     * @param array<int, array{product_id: int, customer_id: int|null}> $watches
     * @return array<int, float> price by the key of $watches; a watch whose product has no price in
     *   that website right now (disabled, not assigned, hidden as out of stock) is left out
     */
    public function read(array $watches): array
    {
        $groupsAndWebsites = $this->groupsAndWebsites($watches);

        // One query per index table: a single one by default, more when the store splits the price
        // index by website or customer group.
        $tables = [];
        foreach ($watches as $key => $watch) {
            [$groupId, $websiteId] = $groupsAndWebsites[$key];
            $table = $this->indexTable($groupId, $websiteId);
            $tables[$table]['entity_id'][$watch['product_id']] = $watch['product_id'];
            $tables[$table]['customer_group_id'][$groupId] = $groupId;
            $tables[$table]['website_id'][$websiteId] = $websiteId;
        }

        $indexed = [];
        foreach ($tables as $table => $filters) {
            foreach ($this->fetchPrices($table, $filters) as $row) {
                $indexed[$this->priceKey(
                    (int) $row['entity_id'],
                    (int) $row['customer_group_id'],
                    (int) $row['website_id']
                )] = $row['min_price'];
            }
        }

        $prices = [];
        foreach ($watches as $key => $watch) {
            $price = $indexed[$this->priceKey($watch['product_id'], ...$groupsAndWebsites[$key])] ?? null;
            if ($price !== null) {
                // The index keeps 6 decimals and the watch 4; without this the difference alone
                // could look like a drop.
                $prices[$key] = round((float) $price, 4);
            }
        }

        return $prices;
    }

    /**
     * @param array<int, array{product_id: int, customer_id: int|null}> $watches
     * @return array<int, array{int, int}> customer group id and website id by the key of $watches
     */
    private function groupsAndWebsites(array $watches): array
    {
        $guest = [Group::NOT_LOGGED_IN_ID, (int) $this->storeManager->getDefaultStoreView()?->getWebsiteId()];

        $customers = [];
        $customerIds = array_unique(array_filter(array_column($watches, 'customer_id')));
        if ($customerIds !== []) {
            $connection = $this->resourceConnection->getConnection();
            $select = $connection->select()
                ->from(
                    $this->resourceConnection->getTableName('customer_entity'),
                    ['entity_id', 'group_id', 'website_id']
                )
                ->where('entity_id IN (?)', $customerIds);
            /** @var array{entity_id: int|string, group_id: int|string, website_id: int|string} $row */
            foreach ($connection->fetchAll($select) as $row) {
                $customers[(int) $row['entity_id']] = [(int) $row['group_id'], (int) $row['website_id']];
            }
        }

        return array_map(
            static fn (array $watch): array => $customers[(int) $watch['customer_id']] ?? $guest,
            $watches
        );
    }

    private function indexTable(int $groupId, int $websiteId): string
    {
        return $this->priceTableResolver->resolve('catalog_product_index_price', [
            $this->dimensionFactory->create(CustomerGroupDimensionProvider::DIMENSION_NAME, (string) $groupId),
            $this->dimensionFactory->create(WebsiteDimensionProvider::DIMENSION_NAME, (string) $websiteId),
        ]);
    }

    /**
     * @param array<string, int[]> $filters
     * @return array<int, array{
     *     entity_id: int|string,
     *     customer_group_id: int|string,
     *     website_id: int|string,
     *     min_price: string|null
     * }>
     */
    private function fetchPrices(string $table, array $filters): array
    {
        $connection = $this->resourceConnection->getConnection();
        $select = $connection->select()
            ->from($table, ['entity_id', 'customer_group_id', 'website_id', 'min_price']);
        foreach ($filters as $column => $values) {
            $select->where($column . ' IN (?)', array_values($values));
        }

        /**
         * @var array<int, array{
         *     entity_id: int|string,
         *     customer_group_id: int|string,
         *     website_id: int|string,
         *     min_price: string|null
         * }> $rows
         */
        $rows = $connection->fetchAll($select);

        return $rows;
    }

    private function priceKey(int $productId, int $groupId, int $websiteId): string
    {
        return $productId . '-' . $groupId . '-' . $websiteId;
    }
}
