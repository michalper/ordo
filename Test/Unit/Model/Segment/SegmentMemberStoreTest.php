<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\Segment;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Ordo\Automation\Model\Segment\SegmentMemberStore;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
class SegmentMemberStoreTest extends TestCase
{
    /** @var array<int, array<int, array{0: string, 1: array<int, mixed>}>> select index => recorded calls */
    private array $selects = [];

    private AdapterInterface&MockObject $connection;

    protected function setUp(): void
    {
        $this->selects = [];
        $this->connection = $this->createMock(AdapterInterface::class);
        $this->connection->method('select')->willReturnCallback(function (): Select {
            $index = count($this->selects);
            $this->selects[$index] = [];
            $select = $this->createStub(Select::class);
            foreach (['from', 'join', 'where', 'order', 'limitPage'] as $method) {
                $select->method($method)->willReturnCallback(
                    function (mixed ...$args) use ($select, $index, $method): Select {
                        while ($args !== [] && end($args) === null) {
                            array_pop($args);
                        }
                        $this->selects[$index][] = [$method, $args];

                        return $select;
                    }
                );
            }

            return $select;
        });
        $this->connection->method('quoteInto')->willReturnCallback(
            static fn (string $text, mixed $value): string => str_replace('?', "'" . $value . "'", $text)
        );
    }

    private function makeStore(): SegmentMemberStore
    {
        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($this->connection);
        $resourceConnection->method('getTableName')->willReturnCallback(static fn (string $t): string => 'pfx_' . $t);

        return new SegmentMemberStore($resourceConnection);
    }

    public function testReplaceInsertsNewMembersDeletesGoneOnesAndStampsTheSegment(): void
    {
        $this->connection->method('fetchCol')->willReturn(['1', '2', '3']);
        $this->connection->expects(self::once())->method('insertFromSelect')->with(
            self::isInstanceOf(Select::class),
            'pfx_ordo_segment_member',
            ['segment_id', 'customer_id'],
            AdapterInterface::INSERT_IGNORE
        )->willReturn('INSERT IGNORE ...');
        $this->connection->expects(self::once())->method('query')->with('INSERT IGNORE ...');
        $this->connection->expects(self::once())->method('delete')->with(
            'pfx_ordo_segment_member',
            ['segment_id = ?' => 7, 'customer_id IN (?)' => [1]]
        );
        $this->connection->expects(self::once())->method('update')->with(
            'pfx_ordo_segment',
            ['members_computed_at' => '2026-12-19 10:00:00'],
            ['entity_id = ?' => 7]
        );

        $changes = $this->makeStore()->replace(7, [2, '3', 4, 5, 4, 'x'], '2026-12-19 10:00:00');

        self::assertSame(['joined' => [4, 5], 'left' => [1]], $changes);

        self::assertSame([
            ['from', ['pfx_ordo_segment_member', ['customer_id']]],
            ['where', ['segment_id = ?', 7]],
            ['order', ['customer_id ASC']],
        ], $this->selects[0]);
        [$from, $where] = $this->selects[1];
        self::assertSame('pfx_customer_entity', $from[1][0]);
        self::assertSame('7', (string) $from[1][1][0]);
        self::assertSame('entity_id', $from[1][1][1]);
        self::assertSame(['where', ['entity_id IN (?)', [4, 5]]], $where);
    }

    public function testReplaceOfAnUnchangedSegmentOnlyStampsIt(): void
    {
        $this->connection->method('fetchCol')->willReturn(['1', '2']);
        $this->connection->expects(self::never())->method('insertFromSelect');
        $this->connection->expects(self::never())->method('delete');
        $this->connection->expects(self::once())->method('update');

        self::assertSame(
            ['joined' => [], 'left' => []],
            $this->makeStore()->replace(7, [2, 1], '2026-12-19 10:00:00')
        );
    }

    public function testReplaceWritesInChunksOfAThousand(): void
    {
        $this->connection->method('fetchCol')->willReturn(range(5001, 6001));
        $this->connection->expects(self::exactly(2))->method('insertFromSelect')->willReturn('INSERT');
        $deleted = [];
        $this->connection->expects(self::exactly(2))->method('delete')->willReturnCallback(
            static function (string $table, array $where) use (&$deleted): int {
                $deleted[] = [count($where['customer_id IN (?)']), $where['customer_id IN (?)'][0]];

                return 1;
            }
        );

        $this->makeStore()->replace(9, range(1, 1001), 'now');

        self::assertSame(1000, SegmentMemberStore::WRITE_CHUNK_SIZE);
        $insertedIds = array_map(static fn (array $calls): array => $calls[1][1][1], array_slice($this->selects, 1));
        self::assertSame([range(1, 1000), [1001]], $insertedIds);
        self::assertSame([[1000, 5001], [1, 6001]], $deleted);
    }

    public function testGetComputedAtReadsTheSegmentColumn(): void
    {
        $this->connection->method('fetchOne')->willReturnOnConsecutiveCalls('2026-12-19 10:00:00', false, null);
        $store = $this->makeStore();

        self::assertSame('2026-12-19 10:00:00', $store->getComputedAt(4));
        self::assertNull($store->getComputedAt(4));
        self::assertNull($store->getComputedAt(4));
        self::assertSame([
            ['from', ['pfx_ordo_segment', ['members_computed_at']]],
            ['where', ['entity_id = ?', 4]],
        ], $this->selects[0]);
    }

    public function testFetchCustomerIdsReturnsEveryMemberAscendingAsIntegers(): void
    {
        $this->connection->method('fetchCol')->willReturn(['3', '10']);

        self::assertSame([3, 10], $this->makeStore()->fetchCustomerIds(6));
        self::assertSame([
            ['from', ['pfx_ordo_segment_member', ['customer_id']]],
            ['where', ['segment_id = ?', 6]],
            ['order', ['customer_id ASC']],
        ], $this->selects[0]);
    }

    public function testFetchCustomerIdsPageLimitsToTheRequestedPage(): void
    {
        $this->connection->method('fetchCol')->willReturn(['21']);

        self::assertSame([21], $this->makeStore()->fetchCustomerIdsPage(6, 20, 2));
        self::assertSame([
            ['from', ['pfx_ordo_segment_member', ['customer_id']]],
            ['where', ['segment_id = ?', 6]],
            ['order', ['customer_id ASC']],
            ['limitPage', [2, 20]],
        ], $this->selects[0]);
    }

    public function testCountMembersCountsTheSegmentRows(): void
    {
        $this->connection->method('fetchOne')->willReturn('42');

        self::assertSame(42, $this->makeStore()->countMembers(6));
        self::assertSame('pfx_ordo_segment_member', $this->selects[0][0][1][0]);
        self::assertSame('COUNT(*)', (string) $this->selects[0][0][1][1][0]);
        self::assertSame(['where', ['segment_id = ?', 6]], $this->selects[0][1]);
    }

    public function testCountSharedMembersJoinsTheTwoSegmentsOnCustomer(): void
    {
        $this->connection->method('fetchOne')->willReturn('5');

        self::assertSame(5, $this->makeStore()->countSharedMembers(1, 2));
        [$from, $join, $where] = $this->selects[0];
        self::assertSame(['a' => 'pfx_ordo_segment_member'], $from[1][0]);
        self::assertSame('COUNT(*)', (string) $from[1][1][0]);
        self::assertSame(
            ['join', [['b' => 'pfx_ordo_segment_member'], "b.segment_id = '2' AND b.customer_id = a.customer_id", []]],
            $join
        );
        self::assertSame(['where', ['a.segment_id = ?', 1]], $where);
    }

    public function testFetchEnabledSegmentNamesByCustomerGroupsNamesPerCustomer(): void
    {
        $this->connection->expects(self::once())->method('fetchAll')->willReturn([
            ['customer_id' => '10', 'name' => 'VIP'],
            ['customer_id' => '30', 'name' => 'Lapsed'],
            ['customer_id' => '10', 'name' => 'Wholesale'],
        ]);

        self::assertSame(
            [10 => ['VIP', 'Wholesale'], 30 => ['Lapsed']],
            $this->makeStore()->fetchEnabledSegmentNamesByCustomer([10, '30'])
        );
        self::assertSame([
            ['from', [['m' => 'pfx_ordo_segment_member'], ['customer_id']]],
            ['join', [['s' => 'pfx_ordo_segment'], 's.entity_id = m.segment_id', ['name']]],
            ['where', ['m.customer_id IN (?)', [10, 30]]],
            ['where', ['s.enabled = ?', 1]],
            ['where', ['s.members_computed_at IS NOT NULL']],
            ['order', [['s.entity_id ASC']]],
        ], $this->selects[0]);
    }

    public function testFetchEnabledSegmentNamesByCustomerSkipsTheQueryForNoCustomers(): void
    {
        $this->connection->expects(self::never())->method('fetchAll');

        self::assertSame([], $this->makeStore()->fetchEnabledSegmentNamesByCustomer([]));
    }

    public function testACustomerIsOnTheListOnlyOfASwitchedOnAndCountedSegment(): void
    {
        $this->connection->expects(self::exactly(2))->method('fetchOne')->willReturnOnConsecutiveCalls('7', false);
        $store = $this->makeStore();

        self::assertTrue($store->isOnList(7, 42));
        self::assertFalse($store->isOnList(7, 43));
        self::assertSame([
            ['from', [['m' => 'pfx_ordo_segment_member'], ['segment_id']]],
            ['join', [['s' => 'pfx_ordo_segment'], 's.entity_id = m.segment_id', []]],
            ['where', ['m.segment_id = ?', 7]],
            ['where', ['m.customer_id = ?', 42]],
            ['where', ['s.enabled = ?', 1]],
            ['where', ['s.members_computed_at IS NOT NULL']],
        ], $this->selects[0]);
    }
}
