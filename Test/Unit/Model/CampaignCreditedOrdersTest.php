<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Ordo\Automation\Model\CampaignOutcomeLogger;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Which log rows the orders of a campaign report are read from, and the rates worked out of them.
 */
#[AllowMockObjectsWithoutExpectations]
class CampaignCreditedOrdersTest extends TestCase
{
    private const string FROM = '2026-12-01 00:00:00';
    private const string TO = '2026-12-08 00:00:00';

    /** @var list<array<string, mixed>> the where() calls of each select, in creation order */
    private array $where = [];

    /**
     * @param callable(CampaignOutcomeLogger): mixed $read
     * @param array<string, mixed> $expected
     */
    #[DataProvider('orderQueries')]
    public function testOrdersAreReadFromTheRowsOfTheReport(callable $read, int $query, array $expected): void
    {
        $read($this->logger([[], [], []]));

        self::assertSame(['order_id IS NOT NULL' => null] + $expected, $this->where[$query]);
        self::assertSame(['so.state IS NULL OR so.state != ?' => 'canceled'], $this->where[$query + 1]);
    }

    /**
     * @return iterable<string, array{callable(CampaignOutcomeLogger): mixed, int, array<string, mixed>}>
     */
    public static function orderQueries(): iterable
    {
        $from = new \DateTimeImmutable(self::FROM);
        $to = new \DateTimeImmutable(self::TO);
        $window = ['is_holdout = ?' => 0, 'sent_at >= ?' => self::FROM, 'sent_at < ?' => self::TO];

        yield 'all campaigns' => [static fn ($logger) => $logger->getStats(), 1, ['is_holdout = ?' => 0]];
        yield 'one campaign' => [
            static fn ($logger) => $logger->getStats(5),
            1,
            ['is_holdout = ?' => 0, 'campaign_id = ?' => 5],
        ];
        yield 'time window' => [static fn ($logger) => $logger->getStatsForWindow($from, $to), 1, $window];
        yield 'control group' => [static fn ($logger) => $logger->getHoldoutStats(), 1, ['is_holdout = ?' => 1]];
        yield 'control group of one campaign' => [
            static fn ($logger) => $logger->getHoldoutStats(5),
            1,
            ['is_holdout = ?' => 1, 'campaign_id = ?' => 5],
        ];
        yield 'totals' => [static fn ($logger) => $logger->getOrderTotals(), 0, ['is_holdout = ?' => 0]];
        yield 'totals of a time window' => [
            static fn ($logger) => $logger->getOrderTotalsForWindow($from, $to),
            0,
            $window,
        ];
    }

    public function testRatesAreRoundedToOneDecimalAndEachVariantGetsItsOwnOrders(): void
    {
        $logger = $this->logger([
            [
                ['campaign_id' => '5', 'variant' => 'a', 'sent' => '3'],
                ['campaign_id' => '5', 'variant' => null, 'sent' => '6'],
                ['campaign_id' => '6', 'variant' => 'a', 'sent' => '1'],
            ],
            [
                ['campaign_id' => '5', 'variant' => 'a', 'orders' => '2', 'revenue' => '30.5000'],
                ['campaign_id' => '5', 'variant' => null, 'orders' => '2', 'revenue' => '7.0000'],
            ],
            [],
        ]);

        self::assertSame([
            ['campaign_id' => 5, 'variant' => 'a', 'sent' => 3, 'converted' => 2, 'conversion_rate' => 66.7, 'revenue' => 30.5],
            ['campaign_id' => 5, 'variant' => null, 'sent' => 6, 'converted' => 2, 'conversion_rate' => 33.3, 'revenue' => 7.0],
            ['campaign_id' => 6, 'variant' => 'a', 'sent' => 1, 'converted' => 0, 'conversion_rate' => 0.0, 'revenue' => 0.0],
        ], $logger->getStats());
    }

    public function testWindowRatesAreRoundedToOneDecimal(): void
    {
        $logger = $this->logger([
            [['campaign_id' => '5', 'sent' => '3'], ['campaign_id' => '6', 'sent' => '3']],
            [
                ['campaign_id' => '5', 'orders' => '2', 'revenue' => '30.5000'],
                ['campaign_id' => '6', 'orders' => '1', 'revenue' => '7.0000'],
            ],
        ]);

        self::assertSame([
            5 => ['campaign_id' => 5, 'sent' => 3, 'converted' => 2, 'conversion_rate' => 66.7, 'revenue' => 30.5],
            6 => ['campaign_id' => 6, 'sent' => 3, 'converted' => 1, 'conversion_rate' => 33.3, 'revenue' => 7.0],
        ], $logger->getStatsForWindow(new \DateTimeImmutable(self::FROM), new \DateTimeImmutable(self::TO)));
    }

    /**
     * @param list<list<array<string, mixed>>> $results what each query returns
     */
    private function logger(array $results): CampaignOutcomeLogger
    {
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturnCallback(function (): Select {
            $query = count($this->where);
            $this->where[$query] = [];
            $select = $this->createStub(Select::class);
            foreach (['from', 'distinct', 'joinInner', 'group'] as $method) {
                $select->method($method)->willReturnSelf();
            }
            $select->method('where')->willReturnCallback(
                function (string $condition, mixed $value = null) use ($query, $select): Select {
                    $this->where[$query][$condition] = $value;

                    return $select;
                }
            );

            return $select;
        });
        $connection->method('fetchAll')->willReturnOnConsecutiveCalls(...$results);
        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnArgument(0);

        return new CampaignOutcomeLogger($resourceConnection);
    }
}
