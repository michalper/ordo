<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\OwnerSummary;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Ordo\Automation\Model\CampaignOutcomeLogger;
use Ordo\Automation\Model\Health\CronQueueHealth;
use Ordo\Automation\Model\OwnerSummary\WeeklyOwnerSummary;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
class WeeklyOwnerSummaryTest extends TestCase
{
    private CampaignOutcomeLogger&MockObject $outcomeLogger;
    private AdapterInterface&MockObject $connection;
    private int $stuckMessages = 0;

    /** @var array<int, array{string, mixed}> */
    private array $whereCalls = [];

    /** @var array<int, array<int, mixed>> */
    private array $fromCalls = [];

    /** @var array<int, string> */
    private array $alertMessages = [];

    /** @var array<int|string, string> */
    private array $campaignNames = [];

    protected function setUp(): void
    {
        $this->outcomeLogger = $this->createMock(CampaignOutcomeLogger::class);
        $this->connection = $this->createMock(AdapterInterface::class);
        $this->connection->method('select')->willReturnCallback(function (): Select {
            $select = $this->createMock(Select::class);
            $select->method('from')->willReturnCallback(function (...$args) use ($select) {
                $this->fromCalls[] = array_slice($args, 0, 2);

                return $select;
            });
            $select->method('where')->willReturnCallback(function ($condition, $value = null) use ($select) {
                $this->whereCalls[] = [$condition, $value];

                return $select;
            });
            $select->method('order')->willReturnSelf();

            return $select;
        });
        $this->connection->method('fetchCol')->willReturnCallback(fn (): array => $this->alertMessages);
        $this->connection->method('fetchPairs')->willReturnCallback(fn (): array => $this->campaignNames);
    }

    public function testTotalsAddUpAndTheTopRevenueCampaignIsBest(): void
    {
        $this->stats([
            $this->row(1, 30, 3, 300.0),
            $this->row(2, 40, 2, 120.5),
            $this->row(3, 5, 0, 0.0),
        ]);
        $this->campaignNames = ['1' => 'Win-back', '2' => 'Cart'];

        $summary = $this->summary()->build(new \DateTimeImmutable('2026-12-07'), new \DateTimeImmutable('2026-12-14'));

        self::assertSame(75, $summary['sent']);
        self::assertSame(4, $summary['converted']);
        self::assertSame(5.3, $summary['conversion_rate']);
        self::assertSame(320.5, $summary['revenue']);
        self::assertSame(['name' => 'Win-back', 'sent' => 30, 'converted' => 3, 'revenue' => 300.0], $summary['best']);
        self::assertSame(['name' => 'Cart', 'sent' => 40, 'conversion_rate' => 5.0], $summary['weakest']);
        self::assertContains(['entity_id IN (?)', [1, 2]], $this->whereCalls);
        self::assertContains(['ordo_campaign', ['entity_id', 'name']], $this->fromCalls);
    }

    public function testAQuietWeekHasNoBestNoWeakestAndAZeroRate(): void
    {
        $this->stats([]);

        $summary = $this->summary()->build(new \DateTimeImmutable('2026-12-07'), new \DateTimeImmutable('2026-12-14'));

        self::assertSame(0, $summary['sent']);
        self::assertSame(0.0, $summary['conversion_rate']);
        self::assertSame(0.0, $summary['revenue']);
        self::assertNull($summary['best']);
        self::assertNull($summary['weakest']);
        self::assertSame([], $summary['alerts']);
        self::assertSame([], array_filter($this->fromCalls, static fn (array $call): bool => $call[0] === 'ordo_campaign'));
    }

    public function testTheBestCampaignIsTheOneWithMoreRevenueNotTheFirst(): void
    {
        $this->stats([$this->row(1, 30, 1, 50.0), $this->row(2, 30, 1, 80.0)]);
        $this->campaignNames = ['1' => 'A', '2' => 'B'];

        $summary = $this->summary()->build(new \DateTimeImmutable('2026-12-07'), new \DateTimeImmutable('2026-12-14'));

        self::assertSame('B', $summary['best']['name'] ?? null);
        self::assertSame('A', $summary['weakest']['name'] ?? null);
    }

    public function testNoBestWithoutRevenueAndAnUnnamedCampaignShowsItsNumber(): void
    {
        $this->stats([$this->row(7, 30, 0, 0.0), $this->row(8, 20, 2, 0.0)]);

        $summary = $this->summary()->build(new \DateTimeImmutable('2026-12-07'), new \DateTimeImmutable('2026-12-14'));

        self::assertNull($summary['best']);
        self::assertSame(['name' => '#7', 'sent' => 30, 'conversion_rate' => 0.0], $summary['weakest']);
    }

    /**
     * Ranking needs at least two campaigns with enough sends: one alone isn't "weakest" of
     * anything, and a campaign below the minimum isn't judged at all.
     */
    public function testNoWeakestWithOnlyOneCampaignAboveTheMinimum(): void
    {
        $this->stats([
            $this->row(1, WeeklyOwnerSummary::MIN_SENT_FOR_WEAKEST, 1, 10.0),
            $this->row(2, WeeklyOwnerSummary::MIN_SENT_FOR_WEAKEST - 1, 0, 0.0),
        ]);
        $this->campaignNames = ['1' => 'A'];

        $summary = $this->summary()->build(new \DateTimeImmutable('2026-12-07'), new \DateTimeImmutable('2026-12-14'));

        self::assertNull($summary['weakest']);
        self::assertSame('A', $summary['best']['name'] ?? null);
    }

    public function testAlertsComeFromTheWeekAndAStuckQueueIsAdded(): void
    {
        $this->stats([]);
        $this->alertMessages = ['Campaign #3 revenue dropped 40%', 'Campaign #4 converts far below its peers'];
        $this->stuckMessages = 12;

        $summary = $this->summary()->build(
            new \DateTimeImmutable('2026-12-07 07:00:00'),
            new \DateTimeImmutable('2026-12-14 07:00:00')
        );

        self::assertSame([
            'Campaign #3 revenue dropped 40%',
            'Campaign #4 converts far below its peers',
            '12 queued campaign messages have been waiting for more than 15 minutes. Check that the Ordo queue consumers are running.',
        ], $summary['alerts']);
        self::assertContains(['ordo_anomaly_alert', ['message']], $this->fromCalls);
        self::assertContains(['detected_at >= ?', '2026-12-07 07:00:00'], $this->whereCalls);
        self::assertContains(['detected_at < ?', '2026-12-14 07:00:00'], $this->whereCalls);
    }

    /**
     * @param list<array{campaign_id: int, sent: int, converted: int, conversion_rate: float, revenue: float}> $rows
     */
    private function stats(array $rows): void
    {
        $byId = [];
        foreach ($rows as $row) {
            $byId[$row['campaign_id']] = $row;
        }
        $this->outcomeLogger->method('getStatsForWindow')->willReturn($byId);
        // One order less than the campaigns add up to: it counts for two of them.
        $orders = array_sum(array_column($rows, 'converted'));
        $this->outcomeLogger->method('getOrderTotalsForWindow')->willReturn(
            $orders > 1 ? ['orders' => $orders - 1, 'revenue' => 320.5] : ['orders' => 0, 'revenue' => 0.0]
        );
    }

    /**
     * @return array{campaign_id: int, sent: int, converted: int, conversion_rate: float, revenue: float}
     */
    private function row(int $campaignId, int $sent, int $converted, float $revenue): array
    {
        return [
            'campaign_id' => $campaignId,
            'sent' => $sent,
            'converted' => $converted,
            'conversion_rate' => round($converted / $sent * 100, 1),
            'revenue' => $revenue,
        ];
    }

    private function summary(): WeeklyOwnerSummary
    {
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($this->connection);
        $resource->method('getTableName')->willReturnArgument(0);

        $health = $this->createStub(CronQueueHealth::class);
        $health->method('countStuckQueueMessages')->willReturnCallback(fn (): int => $this->stuckMessages);

        return new WeeklyOwnerSummary($resource, $this->outcomeLogger, $health);
    }
}
