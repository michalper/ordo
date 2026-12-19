<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\CohortRetention;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Ordo\Automation\Model\CohortRetention\CohortRetentionTableBuilder;
use PHPUnit\Framework\TestCase;

/**
 * Every select the builder makes is recorded call by call (Zend_Db_Expr arguments as their SQL
 * text), so the exact SQL fragments are asserted; the aggregation itself is checked on the rows
 * handed to insertMultiple(). CohortRetentionGridCollectionTest (Test/Integration) runs it against
 * a real database.
 */
class CohortRetentionTableBuilderTest extends TestCase
{
    /** @var list<list<array{0: string, 1: list<mixed>}>> */
    private array $selects = [];

    /** @var list<list<array<string, mixed>>> */
    private array $fetchAllQueue = [];

    /** @var list<array<int|string, int|string>> */
    private array $fetchPairsQueue = [];

    /** @var list<array{0: string, 1: list<mixed>}> */
    private array $writes = [];

    private function connection(): AdapterInterface
    {
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturnCallback(fn () => $this->recordingSelect());
        $connection->method('fetchAll')->willReturnCallback(function (Select $select) {
            $this->writes[] = ['fetchAll', [$this->selectIndex($select)]];
            return array_shift($this->fetchAllQueue) ?? [];
        });
        $connection->method('fetchPairs')->willReturnCallback(function (Select $select) {
            $this->writes[] = ['fetchPairs', [$this->selectIndex($select)]];
            return array_shift($this->fetchPairsQueue) ?? [];
        });
        foreach (['beginTransaction', 'commit', 'rollBack'] as $method) {
            $connection->method($method)->willReturnCallback(function () use ($method, $connection) {
                $this->writes[] = [$method, []];
                return $connection;
            });
        }
        $connection->method('delete')->willReturnCallback(function (...$args) {
            $this->writes[] = ['delete', $args];
            return 0;
        });
        $connection->method('insertMultiple')->willReturnCallback(function (...$args) {
            $this->writes[] = ['insertMultiple', $args];
            return count($args[1]);
        });
        $connection->method('update')->willReturnCallback(function (...$args) {
            $this->writes[] = ['update', $this->normalize($args)];
            return 0;
        });

        return $connection;
    }

    private function recordingSelect(): Select
    {
        $index = count($this->selects);
        $this->selects[$index] = [];
        $select = $this->createStub(Select::class);
        foreach (['from', 'where', 'group', 'order', 'limit', 'distinct'] as $method) {
            $select->method($method)->willReturnCallback(function (...$args) use ($method, $index, $select) {
                // Drop the stub's trailing default arguments (where()'s $type etc.).
                while ($args !== [] && end($args) === null) {
                    array_pop($args);
                }
                $this->selects[$index][] = [$method, $this->normalize($args)];
                return $select;
            });
        }
        $select->method('__toString')->willReturn('select#' . $index);

        return $select;
    }

    private function selectIndex(Select $select): int
    {
        return (int) substr((string) $select, 7);
    }

    /**
     * @param array<int|string, mixed> $args
     * @return array<int|string, mixed>
     */
    private function normalize(array $args): array
    {
        foreach ($args as $key => $arg) {
            if ($arg instanceof \Zend_Db_Expr) {
                $args[$key] = 'EXPR ' . $arg;
            } elseif ($arg instanceof Select) {
                $args[$key] = (string) $arg;
            } elseif (is_array($arg)) {
                $args[$key] = $this->normalize($arg);
            }
        }

        return $args;
    }

    private function builder(AdapterInterface $connection): CohortRetentionTableBuilder
    {
        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(static fn (string $t) => 'pfx_' . $t);

        return new CohortRetentionTableBuilder($resourceConnection);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function insertedRows(): array
    {
        $rows = [];
        foreach ($this->writes as [$method, $args]) {
            if ($method === 'insertMultiple') {
                array_push($rows, ...$args[1]);
            }
        }

        return $rows;
    }

    public function testCountsCohortsPerCustomerAndPerAcquisitionCampaignWithTheExactQueries(): void
    {
        $this->fetchAllQueue = [
            [
                ['customer_id' => '5', 'first_order_id' => '50', 'cohort_month' => '2025-11-01'],
                ['customer_id' => '8', 'first_order_id' => '80', 'cohort_month' => '2025-11-01'],
                ['customer_id' => '9', 'first_order_id' => '90', 'cohort_month' => '2026-01-01'],
            ],
            [
                ['customer_id' => '5', 'order_month' => '2025-11-01'],
                ['customer_id' => '5', 'order_month' => '2026-02-01'],
                ['customer_id' => '8', 'order_month' => '2025-11-01'],
                ['customer_id' => '9', 'order_month' => '2026-01-01'],
                ['customer_id' => '9', 'order_month' => '2026-02-01'],
                // First order placed between the two queries: left for the next run.
                ['customer_id' => '7', 'order_month' => '2026-02-01'],
            ],
        ];
        $this->fetchPairsQueue = [['50' => '12']];

        self::assertSame(6, $this->builder($this->connection())->rebuild());

        self::assertSame([
            ['from', ['pfx_sales_order', [
                'customer_id',
                'first_order_id' => 'EXPR MIN(entity_id)',
                'cohort_month' => "EXPR DATE_FORMAT(MIN(created_at), '%Y-%m-01')",
            ]]],
            ['where', ['state != ?', 'canceled']],
            ['where', ['customer_id > ?', 0]],
            ['group', ['customer_id']],
            ['order', ['customer_id ASC']],
            ['limit', [2000]],
        ], $this->selects[0]);
        self::assertSame([
            ['from', ['pfx_ordo_campaign_attribution', [
                'order_id',
                'campaign_id',
                'rn' => 'EXPR ROW_NUMBER() OVER (PARTITION BY order_id ORDER BY attributed_revenue DESC, campaign_id ASC)',
            ]]],
            ['where', ['order_id IN (?)', ['50', '80', '90']]],
        ], $this->selects[1]);
        self::assertSame([
            ['from', [['ranked' => 'select#1'], ['order_id', 'campaign_id']]],
            ['where', ['ranked.rn = ?', 1]],
        ], $this->selects[2]);
        self::assertSame([
            ['distinct', [true]],
            ['from', ['pfx_sales_order', [
                'customer_id',
                'order_month' => "EXPR DATE_FORMAT(created_at, '%Y-%m-01')",
            ]]],
            ['where', ['state != ?', 'canceled']],
            ['where', ['customer_id > ?', 0]],
            ['where', ['customer_id <= ?', 9]],
        ], $this->selects[3]);
        // A short page is the last one: no second customer query.
        self::assertCount(4, $this->selects);

        self::assertEqualsCanonicalizing([
            ['acquisition_campaign_id' => 0, 'cohort_month' => '2025-11-01', 'months_since_first_purchase' => 0, 'cohort_size' => 2, 'active_customers' => 2],
            ['acquisition_campaign_id' => 0, 'cohort_month' => '2025-11-01', 'months_since_first_purchase' => 3, 'cohort_size' => 2, 'active_customers' => 1],
            ['acquisition_campaign_id' => 0, 'cohort_month' => '2026-01-01', 'months_since_first_purchase' => 0, 'cohort_size' => 1, 'active_customers' => 1],
            ['acquisition_campaign_id' => 0, 'cohort_month' => '2026-01-01', 'months_since_first_purchase' => 1, 'cohort_size' => 1, 'active_customers' => 1],
            ['acquisition_campaign_id' => 12, 'cohort_month' => '2025-11-01', 'months_since_first_purchase' => 0, 'cohort_size' => 1, 'active_customers' => 1],
            ['acquisition_campaign_id' => 12, 'cohort_month' => '2025-11-01', 'months_since_first_purchase' => 3, 'cohort_size' => 1, 'active_customers' => 1],
        ], $this->insertedRows());
        self::assertCount(6, $this->insertedRows());
    }

    public function testReplacesTheTableInOneTransactionAndLetsTheDatabaseRoundTheRate(): void
    {
        $this->fetchAllQueue = [
            [['customer_id' => '5', 'first_order_id' => '50', 'cohort_month' => '2025-11-01']],
            [['customer_id' => '5', 'order_month' => '2025-11-01']],
        ];

        $this->builder($this->connection())->rebuild();

        $writes = array_values(array_filter($this->writes, static fn ($w) => !str_starts_with($w[0], 'fetch')));
        self::assertSame([
            ['beginTransaction', []],
            // '' = no WHERE: every row.
            ['delete', ['pfx_ordo_cohort_retention', '']],
            ['insertMultiple', ['pfx_ordo_cohort_retention', [[
                'acquisition_campaign_id' => 0,
                'cohort_month' => '2025-11-01',
                'months_since_first_purchase' => 0,
                'cohort_size' => 1,
                'active_customers' => 1,
            ]]]],
            ['update', [
                'pfx_ordo_cohort_retention',
                ['retention_rate' => 'EXPR ROUND((active_customers / cohort_size) * 100, 1)'],
                '',
            ]],
            ['commit', []],
        ], $writes);
    }

    public function testAStoreWithoutCustomerOrdersEmptiesTheTable(): void
    {
        self::assertSame(0, $this->builder($this->connection())->rebuild());

        $methods = array_column($this->writes, 0);
        self::assertSame(['fetchAll', 'beginTransaction', 'delete', 'update', 'commit'], $methods);
    }

    public function testAFailedWriteRollsBackAndKeepsTheOldRows(): void
    {
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturnCallback(fn () => $this->recordingSelect());
        $connection->method('fetchAll')->willReturn([]);
        $connection->method('delete')->willThrowException(new \RuntimeException('lock wait timeout'));
        $connection->method('rollBack')->willReturnCallback(function () use ($connection) {
            $this->writes[] = ['rollBack', []];
            return $connection;
        });
        $connection->method('commit')->willReturnCallback(function () use ($connection) {
            $this->writes[] = ['commit', []];
            return $connection;
        });

        try {
            $this->builder($connection)->rebuild();
            self::fail('The failure must reach the cron log.');
        } catch (\RuntimeException $e) {
            self::assertSame('lock wait timeout', $e->getMessage());
        }
        self::assertSame([['rollBack', []]], $this->writes);
    }

    public function testAFullPageOfCustomersReadsTheNextPageAfterTheLastCustomerId(): void
    {
        $page = [];
        $months = [];
        for ($id = 1; $id <= 2000; $id++) {
            $page[] = ['customer_id' => (string) $id, 'first_order_id' => (string) ($id * 10), 'cohort_month' => '2026-01-01'];
            $months[] = ['customer_id' => (string) $id, 'order_month' => '2026-01-01'];
        }
        $this->fetchAllQueue = [
            $page,
            $months,
            [['customer_id' => '2001', 'first_order_id' => '20010', 'cohort_month' => '2026-01-01']],
            [['customer_id' => '2001', 'order_month' => '2026-01-01']],
        ];

        self::assertSame(1, $this->builder($this->connection())->rebuild());

        self::assertSame(['where', ['customer_id > ?', 2000]], $this->selects[4][2]);
        self::assertSame(['where', ['customer_id > ?', 2000]], $this->selects[7][3]);
        self::assertSame(['where', ['customer_id <= ?', 2001]], $this->selects[7][4]);
        self::assertCount(8, $this->selects);
        self::assertSame(
            [['acquisition_campaign_id' => 0, 'cohort_month' => '2026-01-01', 'months_since_first_purchase' => 0, 'cohort_size' => 2001, 'active_customers' => 2001]],
            $this->insertedRows()
        );
    }

    public function testRowsAreInsertedInChunksOfOneThousand(): void
    {
        $months = [];
        for ($offset = 0; $offset < 1001; $offset++) {
            $months[] = [
                'customer_id' => '5',
                'order_month' => sprintf('%04d-%02d-01', 2000 + intdiv($offset, 12), $offset % 12 + 1),
            ];
        }
        $this->fetchAllQueue = [
            [['customer_id' => '5', 'first_order_id' => '50', 'cohort_month' => '2000-01-01']],
            $months,
        ];

        self::assertSame(1001, $this->builder($this->connection())->rebuild());

        $chunks = array_map(
            static fn ($w) => count($w[1][1]),
            array_values(array_filter($this->writes, static fn ($w) => $w[0] === 'insertMultiple'))
        );
        self::assertSame([1000, 1], $chunks);
        self::assertSame(1000, $this->insertedRows()[1000]['months_since_first_purchase']);
    }
}
