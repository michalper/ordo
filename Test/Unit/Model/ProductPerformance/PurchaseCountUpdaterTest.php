<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\ProductPerformance;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\FlagManager;
use Ordo\Automation\Model\ProductPerformance\PurchaseCountUpdater;
use PHPUnit\Framework\TestCase;

class PurchaseCountUpdaterTest extends TestCase
{
    private const string ORDER_FLAG = 'ordo_automation_product_performance_order_watermark';
    private const string CANCEL_FLAG = 'ordo_automation_product_performance_cancel_watermark';

    /** @var list<list<array{0: string, 1: array<int, mixed>}>> calls recorded per select, in creation order */
    private array $selectCalls = [];

    /** @var list<string> */
    private array $queries = [];

    /** @var list<array{0: string, 1: mixed}> */
    private array $savedFlags = [];

    /** @var list<array<int, mixed>> */
    private array $updates = [];

    /** @var list<string> */
    private array $transactionCalls = [];

    private function recordingSelect(): Select
    {
        $index = count($this->selectCalls);
        $this->selectCalls[$index] = [];
        $select = $this->createStub(Select::class);
        foreach (['from', 'where', 'joinInner', 'group', 'order', 'limit', 'distinct'] as $method) {
            $select->method($method)->willReturnCallback(
                function (...$args) use ($index, $method, &$select) {
                    // PHPUnit passes the optional parameters' defaults too - drop trailing nulls.
                    while ($args !== [] && end($args) === null) {
                        array_pop($args);
                    }
                    $this->selectCalls[$index][] = [$method, array_map(
                        static fn ($a) => $a instanceof \Zend_Db_Expr ? (string) $a : (is_array($a) ? array_map(
                            static fn ($v) => $v instanceof \Zend_Db_Expr ? (string) $v : $v,
                            $a
                        ) : $a),
                        $args
                    )];

                    return $select;
                }
            );
        }
        $select->method('assemble')->willReturn('SELECT#' . $index);

        return $select;
    }

    /**
     * @param array<string, mixed> $flags
     * @param list<list<string>> $orderIdPages
     * @param list<string> $canceledSkus
     */
    private function makeUpdater(
        array $flags,
        array $orderIdPages,
        array $canceledSkus = [],
        ?\Throwable $queryFailure = null
    ): PurchaseCountUpdater {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturnCallback(fn () => $this->recordingSelect());
        $connection->method('fetchOne')->with('SELECT NOW()')->willReturn('2026-12-19 10:00:00');
        $connection->method('quoteIdentifier')->willReturnCallback(static fn ($t) => '`' . $t . '`');
        $pages = $orderIdPages;
        $connection->method('fetchCol')->willReturnCallback(
            function () use (&$pages, $canceledSkus) {
                // The order id pages come first; once they run out the next fetchCol() is the
                // canceled-order SKU lookup.
                return $pages !== [] ? array_shift($pages) : $canceledSkus;
            }
        );
        $connection->method('query')->willReturnCallback(
            function (string $sql) use ($queryFailure) {
                $this->queries[] = $sql;
                if ($queryFailure !== null) {
                    throw $queryFailure;
                }

                return $this->createStub(\Zend_Db_Statement_Interface::class);
            }
        );
        foreach (['beginTransaction', 'commit', 'rollBack'] as $method) {
            $connection->method($method)->willReturnCallback(function () use ($method, $connection) {
                $this->transactionCalls[] = $method;

                return $connection;
            });
        }
        $connection->method('update')->willReturnCallback(
            function (...$args) {
                $this->updates[] = $args;

                return 1;
            }
        );

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(static fn (string $t) => 'p_' . $t);

        $flagManager = $this->createStub(FlagManager::class);
        $flagManager->method('getFlagData')->willReturnCallback(static function (string $code) use (&$flags) {
            return $flags[$code] ?? null;
        });
        $flagManager->method('saveFlag')->willReturnCallback(function (string $code, $value) use (&$flags) {
            $flags[$code] = $value;
            $this->savedFlags[] = [$code, $value];

            return $this->createStub(FlagManager::class);
        });

        return new PurchaseCountUpdater($resourceConnection, $flagManager);
    }

    /**
     * @return list<array{0: string, 1: array<int, mixed>}>
     */
    private static function purchasesSelectCalls(): array
    {
        return [
            ['from', [['o' => 'p_sales_order'], []]],
            ['joinInner', [
                ['oi' => 'p_sales_order_item'],
                'oi.order_id = o.entity_id',
                ['sku' => 'oi.sku', 'purchase_count' => 'SUM(oi.qty_ordered)'],
            ]],
            ['where', ['o.state != ?', 'canceled']],
            ['where', ['oi.product_type IS NULL OR oi.product_type != ?', 'configurable']],
            ['where', ['CHAR_LENGTH(oi.sku) <= ?', 64]],
            ['group', ['oi.sku']],
        ];
    }

    public function testFirstRunAddsNewOrdersInBatchesAndOnlyStartsTheCancellationClock(): void
    {
        $fullPage = array_map('strval', range(1, 5000));
        $updater = $this->makeUpdater([], [$fullPage, ['5001', '5002']]);

        self::assertSame(['orders' => 5002, 'recounted_skus' => 0], $updater->update());

        // Order id page, then the purchases select for that page - twice.
        self::assertSame(
            [
                ['from', ['p_sales_order', ['entity_id']]],
                ['where', ['entity_id > ?', 0]],
                ['order', ['entity_id ASC']],
                ['limit', [5000]],
            ],
            $this->selectCalls[0]
        );
        self::assertSame(
            array_merge(self::purchasesSelectCalls(), [
                ['where', ['o.entity_id > ?', 0]],
                ['where', ['o.entity_id <= ?', 5000]],
            ]),
            $this->selectCalls[1]
        );
        self::assertSame(['where', ['entity_id > ?', 5000]], $this->selectCalls[2][1]);
        self::assertSame(
            [['where', ['o.entity_id > ?', 5000]], ['where', ['o.entity_id <= ?', 5002]]],
            array_slice($this->selectCalls[3], 6)
        );
        self::assertCount(4, $this->selectCalls, 'a short page ends the loop without another lookup');

        self::assertSame(
            [
                'INSERT INTO `p_ordo_product_performance` (sku, purchase_count) SELECT#1 ON DUPLICATE KEY UPDATE '
                . '`p_ordo_product_performance`.purchase_count = `p_ordo_product_performance`.purchase_count '
                . '+ VALUES(purchase_count)',
                'INSERT INTO `p_ordo_product_performance` (sku, purchase_count) SELECT#3 ON DUPLICATE KEY UPDATE '
                . '`p_ordo_product_performance`.purchase_count = `p_ordo_product_performance`.purchase_count '
                . '+ VALUES(purchase_count)',
            ],
            $this->queries
        );
        self::assertSame(
            [[self::ORDER_FLAG, 5000], [self::ORDER_FLAG, 5002], [self::CANCEL_FLAG, '2026-12-19 10:00:00']],
            $this->savedFlags
        );
        self::assertSame([], $this->updates);
    }

    public function testStopsAfterTheBatchCapAndLeavesTheRestForTheNextRun(): void
    {
        $pages = [];
        for ($batch = 0; $batch < 101; $batch++) {
            $pages[] = array_map('strval', range($batch * 5000 + 1, ($batch + 1) * 5000));
        }
        $updater = $this->makeUpdater([self::CANCEL_FLAG => '2026-12-19 09:30:00'], $pages);

        self::assertSame(500000, $updater->update()['orders']);
        self::assertCount(
            100,
            array_filter($this->queries, static fn (string $q): bool => str_contains($q, '+ VALUES(purchase_count)'))
        );
        $orderIdLookups = array_filter(
            $this->selectCalls,
            static fn (array $calls): bool => $calls[0] === ['from', ['p_sales_order', ['entity_id']]]
        );
        self::assertCount(100, $orderIdLookups, 'the 101st page is left for the next run');
        self::assertContains([self::ORDER_FLAG, 500000], $this->savedFlags);
    }

    public function testNoNewOrdersWritesNothing(): void
    {
        $updater = $this->makeUpdater([self::ORDER_FLAG => 77, self::CANCEL_FLAG => '2026-12-19 09:30:00'], [[]]);

        self::assertSame(['orders' => 0, 'recounted_skus' => 0], $updater->update());
        self::assertSame(['where', ['entity_id > ?', 77]], $this->selectCalls[0][1]);
        self::assertSame([], $this->queries);
        self::assertSame([[self::CANCEL_FLAG, '2026-12-19 10:00:00']], $this->savedFlags);
    }

    public function testRecountsTheSkusOfOrdersCanceledSinceTheLastRunFromScratch(): void
    {
        $skus = array_map(static fn ($i) => 'SKU-' . $i, range(1, 501));
        $updater = $this->makeUpdater(
            [self::ORDER_FLAG => 900, self::CANCEL_FLAG => '2026-12-19 09:30:00'],
            [[]],
            $skus
        );

        self::assertSame(['orders' => 0, 'recounted_skus' => 501], $updater->update());

        self::assertSame(
            [
                ['distinct', [true]],
                ['from', [['o' => 'p_sales_order'], []]],
                ['joinInner', [['oi' => 'p_sales_order_item'], 'oi.order_id = o.entity_id', ['sku' => 'oi.sku']]],
                ['where', ['o.updated_at >= ?', '2026-12-19 09:30:00']],
                ['where', ['o.state = ?', 'canceled']],
                ['where', ['o.entity_id <= ?', 900]],
                ['where', ['CHAR_LENGTH(oi.sku) <= ?', 64]],
            ],
            $this->selectCalls[1]
        );
        // Two chunks (500 + 1): each zeroes its SKUs, then recounts them over counted orders only.
        self::assertSame(
            [
                ['p_ordo_product_performance', ['purchase_count' => 0], ['sku IN (?)' => array_slice($skus, 0, 500)]],
                ['p_ordo_product_performance', ['purchase_count' => 0], ['sku IN (?)' => ['SKU-501']]],
            ],
            $this->updates
        );
        self::assertSame(
            array_merge(self::purchasesSelectCalls(), [
                ['where', ['oi.sku IN (?)', ['SKU-501']]],
                ['where', ['o.entity_id <= ?', 900]],
            ]),
            $this->selectCalls[3]
        );
        self::assertSame(
            'INSERT INTO `p_ordo_product_performance` (sku, purchase_count) SELECT#2 ON DUPLICATE KEY UPDATE '
            . '`p_ordo_product_performance`.purchase_count = VALUES(purchase_count)',
            $this->queries[0]
        );
        self::assertCount(2, $this->queries);
        self::assertSame(['beginTransaction', 'commit', 'beginTransaction', 'commit'], $this->transactionCalls);
        self::assertSame([[self::CANCEL_FLAG, '2026-12-19 10:00:00']], $this->savedFlags);
    }

    public function testAFailedRecountRollsBackAndKeepsTheCancellationWatermark(): void
    {
        $updater = $this->makeUpdater(
            [self::ORDER_FLAG => 900, self::CANCEL_FLAG => '2026-12-19 09:30:00'],
            [[]],
            ['SKU-1'],
            new \RuntimeException('deadlock')
        );

        try {
            $updater->update();
            self::fail('expected the failure to propagate');
        } catch (\RuntimeException $e) {
            self::assertSame('deadlock', $e->getMessage());
        }
        self::assertSame(['beginTransaction', 'rollBack'], $this->transactionCalls);
        self::assertSame([], $this->savedFlags);
    }

    public function testAnEmptyCancellationWatermarkCountsAsTheFirstRun(): void
    {
        $updater = $this->makeUpdater([self::CANCEL_FLAG => ''], [[]], ['SKU-1']);

        self::assertSame(['orders' => 0, 'recounted_skus' => 0], $updater->update());
        self::assertSame([], $this->updates);
    }
}
