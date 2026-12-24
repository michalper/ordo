<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\ProductPerformance;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Ordo\Automation\Model\ProductPerformance\AbandonRateUpdater;
use PHPUnit\Framework\TestCase;

/**
 * Test/Integration/ProductAbandonRateTest runs the same queries against a real database.
 */
class AbandonRateUpdaterTest extends TestCase
{
    /** @var list<array{string, mixed}> */
    private array $where = [];

    /** @var list<array<mixed>> */
    private array $tables = [];

    /** @var list<array{string, mixed, mixed}> */
    private array $calls = [];

    public function testRatesAreStoredForEveryViewedProduct(): void
    {
        $connection = $this->connection([
            ['sku' => 'A', 'views' => '8', 'first_view' => '2026-12-20 10:00:00'],
            ['sku' => '1001', 'views' => '3', 'first_view' => '2026-12-19 09:00:00'],
            ['sku' => 'B', 'views' => '2', 'first_view' => '2026-12-21 08:00:00'],
            ['sku' => 'C', 'views' => '5', 'first_view' => '2026-12-22 08:00:00'],
        ], ['A' => '2', 1001 => '1', 'B' => '10', 'not viewed' => '4']);

        self::assertSame(4, $this->updater($connection)->update());
        self::assertSame([
            ['begin', null, null],
            ['update', ['abandon_rate' => null], 'abandon_rate IS NOT NULL'],
            ['insert', [
                ['sku' => 'A', 'abandon_rate' => 75.0],
                ['sku' => '1001', 'abandon_rate' => 66.7],
                ['sku' => 'B', 'abandon_rate' => 0.0],
                ['sku' => 'C', 'abandon_rate' => 100.0],
            ], ['abandon_rate']],
            ['commit', null, null],
        ], $this->calls);
        self::assertSame([
            ['event_type = ?', 'product_view'],
            ['CHAR_LENGTH(event_key) BETWEEN 1 AND ?', 64],
            ['created_at >= NOW() - INTERVAL ? DAY', 7],
            ['o.created_at >= ?', '2026-12-19 09:00:00'],
            ['o.state != ?', 'canceled'],
        ], $this->where);
        self::assertSame([
            ['ordo_visitor_event', ['sku' => 'event_key', 'views' => 'COUNT(*)', 'first_view' => 'MIN(created_at)']],
            ['event_key'],
            [['o' => 'sales_order'], []],
            [['oi' => 'sales_order_item'], 'oi.order_id = o.entity_id', []],
            [
                ['product' => 'catalog_product_entity'],
                'product.entity_id = oi.product_id',
                ['sku', 'orders' => 'COUNT(DISTINCT o.entity_id)'],
            ],
            ['product.sku'],
        ], $this->tables);
    }

    public function testWithoutViewsOldRatesAreClearedAndOrdersAreNotRead(): void
    {
        self::assertSame(0, $this->updater($this->connection([], null))->update());
        self::assertSame([
            ['begin', null, null],
            ['update', ['abandon_rate' => null], 'abandon_rate IS NOT NULL'],
            ['commit', null, null],
        ], $this->calls);
    }

    public function testManyProductsAreWrittenInPortions(): void
    {
        $views = [];
        for ($i = 0; $i < 1001; $i++) {
            $views[] = ['sku' => 'P' . $i, 'views' => '1', 'first_view' => '2026-12-20 10:00:00'];
        }

        self::assertSame(1001, $this->updater($this->connection($views, []))->update());
        $portions = [];
        foreach ($this->calls as [$name, $rows]) {
            if ($name === 'insert' && is_array($rows)) {
                $portions[] = count($rows);
            }
        }
        self::assertSame([1000, 1], $portions);
    }

    public function testAFailedWriteIsRolledBackAndReported(): void
    {
        $connection = $this->connection([], null, new \RuntimeException('lost connection'));

        try {
            $this->updater($connection)->update();
            self::fail('The error must reach the cron.');
        } catch (\RuntimeException $e) {
            self::assertSame('lost connection', $e->getMessage());
        }
        self::assertSame(['rollback', null, null], end($this->calls));
    }

    private function updater(AdapterInterface $connection): AbandonRateUpdater
    {
        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnArgument(0);

        return new AbandonRateUpdater($resourceConnection);
    }

    /**
     * @param list<array<string, string>> $views
     * @param array<int|string, string>|null $orders null when they must not be read
     */
    private function connection(array $views, ?array $orders, ?\Throwable $commitError = null): AdapterInterface
    {
        $select = $this->createStub(Select::class);
        foreach (['from', 'joinInner', 'group'] as $method) {
            $select->method($method)->willReturnCallback(function (mixed ...$args) use ($select): Select {
                $this->tables[] = array_values(array_filter($args, static fn (mixed $arg): bool => $arg !== null));

                return $select;
            });
        }
        $select->method('where')->willReturnCallback(function (string $condition, mixed $value) use ($select): Select {
            $this->where[] = [$condition, $value];

            return $select;
        });

        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->method('fetchAll')->willReturn($views);
        $connection->method('fetchPairs')->willReturnCallback(static function () use ($orders): array {
            self::assertNotNull($orders);

            return $orders;
        });
        $connection->method('update')->willReturnCallback(function (string $table, array $bind, string $where): int {
            self::assertSame('ordo_product_performance', $table);
            $this->calls[] = ['update', $bind, $where];

            return 0;
        });
        $connection->method('insertOnDuplicate')->willReturnCallback(
            function (string $table, array $rows, array $fields): int {
                self::assertSame('ordo_product_performance', $table);
                $this->calls[] = ['insert', $rows, $fields];

                return 0;
            }
        );
        foreach (['beginTransaction' => 'begin', 'commit' => 'commit', 'rollBack' => 'rollback'] as $method => $name) {
            $connection->method($method)->willReturnCallback(
                function () use ($connection, $name, $commitError): AdapterInterface {
                    if ($name === 'commit' && $commitError !== null) {
                        throw $commitError;
                    }
                    $this->calls[] = [$name, null, null];

                    return $connection;
                }
            );
        }

        return $connection;
    }
}
