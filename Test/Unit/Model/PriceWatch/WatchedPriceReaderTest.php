<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\PriceWatch;

use Magento\Catalog\Model\Indexer\Product\Price\PriceTableResolver;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Indexer\DimensionFactory;
use Magento\Framework\Indexer\Dimension;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use Ordo\Automation\Model\PriceWatch\WatchedPriceReader;
use PHPUnit\Framework\TestCase;

class WatchedPriceReaderTest extends TestCase
{
    /** @var array<int, array{table: string, columns: string[], where: array<string, mixed>}> */
    private array $queries = [];

    /**
     * @param array<int, array<string, mixed>> $customers rows of customer_entity
     * @param array<string, array<int, array<string, mixed>>> $indexRows rows by index table
     */
    private function reader(array $customers, array $indexRows, bool $splitByWebsite = false): WatchedPriceReader
    {
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturnCallback(function (): Select {
            $number = count($this->queries);
            $this->queries[$number] = ['table' => '', 'columns' => [], 'where' => []];
            $select = $this->createStub(Select::class);
            $select->method('from')->willReturnCallback(
                function (string $table, array $columns) use ($select, $number): Select {
                    $this->queries[$number]['table'] = $table;
                    $this->queries[$number]['columns'] = $columns;
                    return $select;
                }
            );
            $select->method('where')->willReturnCallback(
                function (string $condition, array $values) use ($select, $number): Select {
                    $this->queries[$number]['where'][$condition] = $values;
                    return $select;
                }
            );
            return $select;
        });
        $connection->method('fetchAll')->willReturnCallback(function () use ($customers, $indexRows): array {
            $table = $this->queries[count($this->queries) - 1]['table'];
            return $table === 'pfx_customer_entity' ? $customers : $indexRows[$table];
        });

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(static fn (string $t): string => 'pfx_' . $t);

        $dimensionFactory = $this->createStub(DimensionFactory::class);
        $dimensionFactory->method('create')->willReturnCallback(
            static fn (string $name, string $value): Dimension => new Dimension($name, $value)
        );
        $resolver = $this->createStub(PriceTableResolver::class);
        $resolver->method('resolve')->willReturnCallback(
            static fn (string $index, array $dimensions): string => $splitByWebsite
                ? $index . '_' . $dimensions[1]->getName() . $dimensions[1]->getValue()
                : $index
        );

        $store = $this->createStub(StoreInterface::class);
        $store->method('getWebsiteId')->willReturn(1);
        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getDefaultStoreView')->willReturn($store);
        $secondStore = $this->createStub(StoreInterface::class);
        $secondStore->method('getWebsiteId')->willReturn(2);
        $storeManager->method('getStores')->willReturn([1 => $store, 7 => $secondStore]);

        return new WatchedPriceReader($resourceConnection, $resolver, $dimensionFactory, $storeManager);
    }

    /**
     * @return array<string, int|string|null>
     */
    private function row(int $productId, int $groupId, int $websiteId, ?string $price): array
    {
        return [
            'entity_id' => (string) $productId,
            'customer_group_id' => (string) $groupId,
            'website_id' => (string) $websiteId,
            'min_price' => $price,
        ];
    }

    public function testEveryWatcherGetsThePriceOfTheirGroupAndWebsiteFromTwoQueries(): void
    {
        $reader = $this->reader(
            [
                ['entity_id' => '5', 'group_id' => '3', 'website_id' => '2'],
                ['entity_id' => '6', 'group_id' => '1', 'website_id' => '1'],
            ],
            ['catalog_product_index_price' => [
                $this->row(10, 0, 1, '50.000000'),
                $this->row(10, 1, 1, '45.000000'),
                $this->row(10, 3, 2, '66.666667'),
                $this->row(11, 0, 1, null),
            ]]
        );

        $prices = $reader->read([
            101 => ['product_id' => 10, 'customer_id' => 5, 'store_id' => null],
            102 => ['product_id' => 10, 'customer_id' => 6, 'store_id' => null],
            103 => ['product_id' => 10, 'customer_id' => null, 'store_id' => null],
            104 => ['product_id' => 10, 'customer_id' => 999, 'store_id' => null],
            105 => ['product_id' => 11, 'customer_id' => null, 'store_id' => null],
            106 => ['product_id' => 12, 'customer_id' => null, 'store_id' => null],
            107 => ['product_id' => 10, 'customer_id' => 5, 'store_id' => null],
        ]);

        self::assertSame([101 => 66.6667, 102 => 45.0, 103 => 50.0, 104 => 50.0, 107 => 66.6667], $prices);
        self::assertSame(
            [
                [
                    'table' => 'pfx_customer_entity',
                    'columns' => ['entity_id', 'group_id', 'website_id'],
                    'where' => ['entity_id IN (?)' => [5, 6, 999]],
                ],
                [
                    'table' => 'catalog_product_index_price',
                    'columns' => ['entity_id', 'customer_group_id', 'website_id', 'min_price'],
                    'where' => [
                        'entity_id IN (?)' => [10, 11, 12],
                        'customer_group_id IN (?)' => [3, 1, 0],
                        'website_id IN (?)' => [2, 1],
                    ],
                ],
            ],
            $this->queries
        );
    }

    public function testAGuestGetsThePriceOfTheWebsiteTheyAskedOn(): void
    {
        $reader = $this->reader([], ['catalog_product_index_price' => [
            $this->row(10, 0, 1, '50'),
            $this->row(10, 0, 2, '40'),
        ]]);

        self::assertSame([40.0, 50.0, 50.0], $reader->read([
            ['product_id' => 10, 'customer_id' => null, 'store_id' => 7],
            ['product_id' => 10, 'customer_id' => null, 'store_id' => null],
            ['product_id' => 10, 'customer_id' => null, 'store_id' => 99],
        ]));
    }

    public function testAnIndexSplitByWebsiteIsReadTableByTable(): void
    {
        $reader = $this->reader(
            [['entity_id' => 5, 'group_id' => 3, 'website_id' => 2]],
            [
                'catalog_product_index_price_ws1' => [$this->row(10, 0, 1, '50')],
                'catalog_product_index_price_ws2' => [$this->row(10, 3, 2, '40')],
            ],
            true
        );

        self::assertSame([40.0, 50.0], $reader->read([
            ['product_id' => 10, 'customer_id' => 5, 'store_id' => null],
            ['product_id' => 10, 'customer_id' => null, 'store_id' => null],
        ]));
    }

    public function testGuestsOnlyNeedNoCustomerQueryAndNoWatchesNeedNoQuery(): void
    {
        $reader = $this->reader([], ['catalog_product_index_price' => []]);

        self::assertSame([], $reader->read([]));
        self::assertSame([], $this->queries);

        self::assertSame([], $reader->read([['product_id' => 10, 'customer_id' => null, 'store_id' => null]]));
        self::assertSame(['catalog_product_index_price'], array_column($this->queries, 'table'));
    }
}
