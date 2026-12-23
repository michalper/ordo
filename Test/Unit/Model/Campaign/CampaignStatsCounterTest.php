<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\Campaign;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Ordo\Automation\Model\Campaign\CampaignStatsCounter;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class CampaignStatsCounterTest extends TestCase
{
    private AdapterInterface&MockObject $connection;

    /** @var array<int, list<array{0: string, 1: array<int, mixed>}>> calls per select, in creation order */
    private array $calls = [];

    /** @var Select[] */
    private array $selects = [];

    protected function setUp(): void
    {
        $this->connection = $this->createMock(AdapterInterface::class);
        $this->connection->method('select')->willReturnCallback(fn (): Select => $this->recordingSelect());
    }

    public function testCampaignIdsComeOldestRefreshFirstWithNeverCountedCampaignsIncluded(): void
    {
        $this->connection->expects(self::once())->method('fetchCol')->willReturn(['4', 2, 'x', '9']);

        self::assertSame([4, 2, 9], $this->counter()->campaignIdsByOldestRefresh());
        self::assertSame([
            ['from', [['c' => 'ordo_campaign'], ['entity_id']]],
            ['joinLeft', [['s' => 'ordo_campaign_stats'], 's.campaign_id = c.entity_id', []]],
            ['order', [['s.refreshed_at ASC', 'c.entity_id ASC']]],
        ], $this->calls[0]);
    }

    public function testRecountStoresTheCampaignsTotalsFromQueriesBoundToThatCampaign(): void
    {
        $this->connection->expects(self::once())->method('fetchAll')
            ->willReturn([['orders' => '5', 'revenue' => '900']]);
        $this->connection->expects(self::exactly(4))->method('fetchOne')
            ->willReturnOnConsecutiveCalls('12', '3', '250.5000', '80.25');
        $this->connection->expects(self::once())->method('insertOnDuplicate')->with(
            'ordo_campaign_stats',
            [
                'campaign_id' => 7,
                // 12 still in the log + 3 pruned into the rollup
                'sent' => 15,
                'converted' => 5,
                'revenue' => 250.5,
                'avg_converted_clv' => 80.25,
                'refreshed_at' => '2026-12-21 10:00:00',
            ],
            ['sent', 'converted', 'revenue', 'avg_converted_clv', 'refreshed_at']
        );

        $this->counter()->recount(7);

        [$outcome, $creditedRows, $creditedOrders, $pruned, $revenue, $converted, $clv] = $this->calls;
        self::assertSame('ordo_campaign_outcome_log', $outcome[0][1][0]);
        self::assertSame('COUNT(*)', (string) $outcome[0][1][1][0]);
        self::assertSame(['where', ['campaign_id = ?', 7]], $outcome[1]);
        self::assertSame(['where', ['is_holdout = ?', 0]], $outcome[2]);

        // Distinct orders of the campaign's real sends, canceled ones left out.
        self::assertSame(['from', ['ordo_campaign_outcome_log', ['order_id']]], $creditedRows[1]);
        self::assertContains(['where', ['campaign_id = ?', 7]], $creditedRows);
        self::assertContains(['where', ['is_holdout = ?', 0]], $creditedRows);
        self::assertContains(['where', ['so.state IS NULL OR so.state != ?', 'canceled']], $creditedOrders);

        self::assertSame('ordo_campaign_outcome_rollup', $pruned[0][1][0]);
        self::assertSame('COALESCE(SUM(sent), 0)', (string) $pruned[0][1][1][0]);
        self::assertSame(['where', ['campaign_id = ?', 7]], $pruned[1]);
        self::assertSame(['where', ['is_holdout = ?', 0]], $pruned[2]);

        self::assertSame('ordo_campaign_attribution', $revenue[0][1][0]);
        self::assertSame('COALESCE(SUM(attributed_revenue), 0)', (string) $revenue[0][1][1][0]);
        self::assertSame(['where', ['campaign_id = ?', 7]], $revenue[1]);

        // Distinct customers of this campaign who converted - each counts once toward the average.
        self::assertSame([
            ['distinct', [true]],
            ['from', [['o' => 'ordo_campaign_outcome_log'], ['customer_id']]],
            ['joinInner', [['so' => 'sales_order'], 'so.entity_id = o.order_id', []]],
            ['where', ['o.campaign_id = ?', 7]],
            ['where', ['o.is_holdout = ?', 0]],
            ['where', ['so.state IS NULL OR so.state != ?', 'canceled']],
        ], $converted);
        self::assertSame(['from', [['cc' => $this->selects[5]], []]], $clv[0]);
        self::assertSame('joinInner', $clv[1][0]);
        self::assertSame(['clv' => 'ordo_customer_clv_score'], $clv[1][1][0]);
        self::assertSame('clv.customer_id = cc.customer_id', $clv[1][1][1]);
        self::assertSame('AVG(clv.clv_score)', (string) $clv[1][1][2][0]);
    }

    public function testACampaignWithNothingLoggedStoresZerosAndANullAverage(): void
    {
        $this->connection->method('fetchAll')->willReturn([]);
        $this->connection->method('fetchOne')->willReturnOnConsecutiveCalls('0', '0', '0.0000', null);
        $this->connection->expects(self::once())->method('insertOnDuplicate')->with(
            'ordo_campaign_stats',
            self::callback(static fn (array $row): bool => $row['sent'] === 0
                && $row['converted'] === 0
                && $row['revenue'] === 0.0
                && $row['avg_converted_clv'] === null),
            self::anything()
        );

        $this->counter()->recount(3);
    }

    public function testUnreadableResultsFallBackToZero(): void
    {
        $this->connection->method('fetchAll')->willReturn([]);
        $this->connection->method('fetchOne')->willReturn(false);
        $this->connection->expects(self::once())->method('insertOnDuplicate')->with(
            'ordo_campaign_stats',
            self::callback(static fn (array $row): bool => $row['sent'] === 0
                && $row['converted'] === 0
                && $row['revenue'] === 0.0
                && $row['avg_converted_clv'] === null),
            self::anything()
        );

        $this->counter()->recount(3);
    }

    private function counter(): CampaignStatsCounter
    {
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($this->connection);
        $resource->method('getTableName')->willReturnArgument(0);
        $dateTime = $this->createStub(DateTime::class);
        $dateTime->method('gmtDate')->willReturn('2026-12-21 10:00:00');

        return new CampaignStatsCounter($resource, $dateTime);
    }

    private function recordingSelect(): Select
    {
        $index = count($this->selects);
        $this->calls[$index] = [];
        $select = $this->createStub(Select::class);
        foreach (['from', 'where', 'distinct', 'joinLeft', 'joinInner', 'order'] as $method) {
            $select->method($method)->willReturnCallback(
                function (mixed ...$args) use ($index, $method, $select): Select {
                    // The mock passes optional parameters' defaults too; keep only what was given.
                    while ($args !== [] && end($args) === null) {
                        array_pop($args);
                    }
                    $this->calls[$index][] = [$method, $args];

                    return $select;
                }
            );
        }
        $this->selects[$index] = $select;

        return $select;
    }
}
