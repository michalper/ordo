<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\Recommendation;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Ordo\Automation\Model\Recommendation\CoPurchaseIndex;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class CoPurchaseIndexTest extends TestCase
{
    private const string NOW = '2026-12-21 10:00:00';

    /** @var list<array{0: string, 1: mixed}> every fluent call made on any select, in order */
    private array $selectCalls = [];

    private AdapterInterface&MockObject $connection;

    protected function setUp(): void
    {
        $this->selectCalls = [];
        $this->connection = $this->createMock(AdapterInterface::class);
        $this->connection->method('select')->willReturnCallback(fn () => $this->makeSelect());
    }

    public function testSkusAfterPagesThroughEveryOrderedSkuFromTheCursor(): void
    {
        $firstPage = array_map(static fn (int $i): string => sprintf('SKU-%04d', $i), range(1, 500));
        $this->connection->expects(self::exactly(2))->method('fetchCol')
            ->willReturnOnConsecutiveCalls($firstPage, ['SKU-9999']);

        $skus = iterator_to_array($this->makeIndex()->skusAfter('SKU-0000'), false);

        self::assertSame([...$firstPage, 'SKU-9999'], $skus);
        // The second page starts after the last SKU of the first one.
        self::assertSame(
            [['sku > ?', 'SKU-0000'], ['sku > ?', 'SKU-0500']],
            array_values(array_filter($this->whereCalls(), static fn (array $w): bool => $w[0] === 'sku > ?'))
        );
        self::assertContains(['limit', 500], $this->selectCalls);
        self::assertContains(['distinct', true], $this->selectCalls);
        self::assertContains(['from', ['sales_order_item', ['sku']]], $this->selectCalls);
    }

    public function testSkusAfterStopsAfterAShortPage(): void
    {
        $this->connection->expects(self::once())->method('fetchCol')->willReturn(['A', null, 'B']);

        self::assertSame(['A', 'B'], iterator_to_array($this->makeIndex()->skusAfter(''), false));
    }

    public function testRefreshSkuStoresTheRelatedSkusRankedByDistinctBuyers(): void
    {
        $this->connection->method('fetchCol')->willReturn(['7', '8', null, '9']);
        $this->connection->expects(self::once())->method('fetchAll')
            // Every per-buyer part keeps its own ORDER BY/LIMIT, so each one is parenthesised.
            ->with('(PART) UNION ALL (PART) UNION ALL (PART)')
            ->willReturn([
                ['customer_id' => 7, 'sku' => 'SEED'],
                ['customer_id' => 7, 'sku' => 'B'],
                ['customer_id' => 7, 'sku' => 'B'], // same buyer twice counts once
                ['customer_id' => 7, 'sku' => 'C'],
                ['customer_id' => 8, 'sku' => 'C'],
                ['customer_id' => 8, 'sku' => str_repeat('L', 65)], // too long for the column
                ['customer_id' => 8, 'sku' => str_repeat('M', 64)], // exactly fits
                ['sku' => 'NO-BUYER'],
                ['customer_id' => 9, 'sku' => ['not', 'a', 'sku']],
                ['customer_id' => 9, 'sku' => 'A'],
                ['customer_id' => 9, 'sku' => 'B'],
            ]);
        $this->connection->expects(self::once())->method('beginTransaction');
        $this->connection->expects(self::once())->method('delete')
            ->with('ordo_product_co_purchase', ['sku = ?' => 'SEED']);
        $this->connection->expects(self::once())->method('insertOnDuplicate')->with(
            'ordo_product_co_purchase',
            [
                ['sku' => 'SEED', 'related_sku' => 'B', 'buyers' => 2, 'refreshed_at' => self::NOW],
                ['sku' => 'SEED', 'related_sku' => 'C', 'buyers' => 2, 'refreshed_at' => self::NOW],
                ['sku' => 'SEED', 'related_sku' => 'A', 'buyers' => 1, 'refreshed_at' => self::NOW],
                ['sku' => 'SEED', 'related_sku' => str_repeat('M', 64), 'buyers' => 1, 'refreshed_at' => self::NOW],
            ],
            ['buyers', 'refreshed_at']
        );
        $this->connection->expects(self::once())->method('commit');

        self::assertSame(4, $this->makeIndex()->refreshSku('SEED'));
        // Sampled buyers come from the SKU's latest order lines, bounded; each buyer's own
        // history is bounded too and read newest order first.
        self::assertContains(['limit', 200], $this->selectCalls);
        self::assertContains(['limit', 100], $this->selectCalls);
        self::assertContains(['limit', 30], $this->selectCalls);
        self::assertContains(['order', 'o.entity_id DESC'], $this->selectCalls);
        self::assertContains(['o.customer_id = ?', 7], $this->whereCalls());
        self::assertContains(['o.customer_id = ?', 9], $this->whereCalls());
        self::assertContains(['from', [['o' => 'sales_order'], ['customer_id']]], $this->selectCalls);
        self::assertContains(['joinInner', [['oi' => 'sales_order_item'], 'oi.order_id = o.entity_id', ['sku']]], $this->selectCalls);
    }

    public function testRefreshSkuAcceptsASkuOfExactlyTheColumnLength(): void
    {
        $sku = str_repeat('S', 64);
        $this->connection->method('fetchCol')->willReturn([]);
        $this->connection->expects(self::once())->method('delete')
            ->with('ordo_product_co_purchase', ['sku = ?' => $sku]);

        self::assertSame(0, $this->makeIndex()->refreshSku($sku));
    }

    public function testRefreshSkuKeepsOnlyTheStrongestRelatedSkus(): void
    {
        $this->connection->method('fetchCol')->willReturn(['1']);
        $rows = [];
        for ($i = 0; $i < 25; $i++) {
            $rows[] = ['customer_id' => 1, 'sku' => sprintf('R%02d', $i)];
        }
        $this->connection->method('fetchAll')->willReturn($rows);
        $this->connection->expects(self::once())->method('insertOnDuplicate')->with(
            self::anything(),
            self::callback(static fn (array $stored): bool => count($stored) === CoPurchaseIndex::RELATED_PER_SKU
                && $stored[0]['related_sku'] === 'R00'),
            self::anything()
        );

        self::assertSame(CoPurchaseIndex::RELATED_PER_SKU, $this->makeIndex()->refreshSku('SEED'));
    }

    public function testRefreshSkuWithoutBuyersClearsItsRows(): void
    {
        $this->connection->method('fetchCol')->willReturn([]);
        $this->connection->expects(self::never())->method('fetchAll');
        $this->connection->expects(self::once())->method('delete')
            ->with('ordo_product_co_purchase', ['sku = ?' => 'SEED']);
        $this->connection->expects(self::never())->method('insertOnDuplicate');
        $this->connection->expects(self::once())->method('commit');

        self::assertSame(0, $this->makeIndex()->refreshSku('SEED'));
    }

    public function testRefreshSkuSkipsSkusTheTableCannotHold(): void
    {
        $this->connection->expects(self::never())->method('fetchCol');
        $this->connection->expects(self::never())->method('delete');

        self::assertSame(0, $this->makeIndex()->refreshSku(''));
        self::assertSame(0, $this->makeIndex()->refreshSku(str_repeat('S', 65)));
    }

    public function testRefreshSkuRollsBackAndRethrowsOnAFailedWrite(): void
    {
        $this->connection->method('fetchCol')->willReturn([]);
        $this->connection->method('delete')->willThrowException(new \RuntimeException('deadlock'));
        $this->connection->expects(self::once())->method('rollBack');
        $this->connection->expects(self::never())->method('commit');

        $this->expectExceptionMessage('deadlock');
        $this->makeIndex()->refreshSku('SEED');
    }

    public function testDeleteRefreshedBeforeRemovesRowsAFinishedCycleDidNotReach(): void
    {
        $this->connection->expects(self::once())->method('delete')
            ->with('ordo_product_co_purchase', ['refreshed_at < ?' => self::NOW])
            ->willReturn(4);

        self::assertSame(4, $this->makeIndex()->deleteRefreshedBefore(self::NOW));
    }

    public function testRelatedSkusSumsBuyersAcrossSeedsLeavingTheSeedsOut(): void
    {
        $this->connection->expects(self::once())->method('fetchCol')->willReturn(['X', null, 7]);

        self::assertSame(['X', '7'], $this->makeIndex()->relatedSkus(['A', 'B'], 3));
        self::assertContains(['from', ['ordo_product_co_purchase', ['related_sku', 'score' => 'SUM(buyers)']]], $this->selectCalls);
        self::assertContains(['sku IN (?)', ['A', 'B']], $this->whereCalls());
        self::assertContains(['having', ['related_sku NOT IN (?)', ['A', 'B']]], $this->selectCalls);
        self::assertContains(['order', ['score DESC', 'related_sku ASC']], $this->selectCalls);
        self::assertContains(['limit', 3], $this->selectCalls);
    }

    public function testRelatedSkusAsksNothingWithoutSeedsOrRoom(): void
    {
        $this->connection->expects(self::never())->method('fetchCol');

        self::assertSame([], $this->makeIndex()->relatedSkus([], 4));
        self::assertSame([], $this->makeIndex()->relatedSkus(['A'], 0));
    }

    private function makeIndex(): CoPurchaseIndex
    {
        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($this->connection);
        $resourceConnection->method('getTableName')->willReturnCallback(static fn (string $t): string => $t);
        $dateTime = $this->createStub(DateTime::class);
        $dateTime->method('gmtDate')->willReturn(self::NOW);

        return new CoPurchaseIndex($resourceConnection, $dateTime);
    }

    private function makeSelect(): Select
    {
        $select = $this->createStub(Select::class);
        $select->method('__toString')->willReturn('PART');
        foreach (['distinct', 'from', 'joinInner', 'order', 'limit', 'group'] as $method) {
            $select->method($method)->willReturnCallback(function (mixed ...$args) use ($method, $select): Select {
                // PHPUnit passes defaulted parameters along too, e.g. limit(500) arrives as (500, null).
                while ($args !== [] && end($args) === null) {
                    array_pop($args);
                }
                $this->selectCalls[] = [$method, count($args) === 1 ? $args[0] : $args];

                return $select;
            });
        }
        $select->method('where')->willReturnCallback(function (string $cond, mixed $value = null) use ($select): Select {
            $this->selectCalls[] = ['where', [$cond, $value]];

            return $select;
        });
        $select->method('having')->willReturnCallback(function (string $cond, mixed $value = null) use ($select): Select {
            $this->selectCalls[] = ['having', [$cond, $value]];

            return $select;
        });

        return $select;
    }

    /**
     * @return list<array{0: string, 1: mixed}>
     */
    private function whereCalls(): array
    {
        $whereCalls = [];
        foreach ($this->selectCalls as [$method, $args]) {
            if ($method === 'where') {
                $whereCalls[] = $args;
            }
        }

        return $whereCalls;
    }
}
