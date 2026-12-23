<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\Campaign;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\Campaign\SplitWinnerCalculator;
use Ordo\Automation\Model\CampaignAction;
use Ordo\Automation\Model\CampaignOutcomeLogger;
use Ordo\Automation\Model\Config\Source\AbTestDecisionMetric;
use Ordo\Automation\Model\ResourceModel\Campaign\Action as CampaignActionResource;
use Ordo\Automation\Model\ResourceModel\Campaign\Action\Collection as CampaignActionCollection;
use Ordo\Automation\Model\ResourceModel\Campaign\Action\CollectionFactory as CampaignActionCollectionFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SplitWinnerCalculatorTest extends TestCase
{
    private function makeSelect(): Select
    {
        $select = $this->createStub(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('columns')->willReturnSelf();
        $select->method('joinInner')->willReturnSelf();
        $select->method('where')->willReturnSelf();
        $select->method('group')->willReturnSelf();

        return $select;
    }

    private function makeResourceConnection(AdapterInterface $connection): ResourceConnection
    {
        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        return $resourceConnection;
    }

    private function makeConfig(bool $enabled, int $minSampleSize = 100, string $metric = AbTestDecisionMetric::CTR): Config
    {
        $config = $this->createStub(Config::class);
        $config->method('isAbTestAutoWinnerEnabled')->willReturn($enabled);
        $config->method('getAbTestMinSampleSize')->willReturn($minSampleSize);
        $config->method('getAbTestDecisionMetric')->willReturn($metric);

        return $config;
    }

    private function makeOutcomeLogger(array $stats): CampaignOutcomeLogger
    {
        $logger = $this->createStub(CampaignOutcomeLogger::class);
        $logger->method('getStats')->willReturn($stats);

        return $logger;
    }

    /**
     * @param CampaignAction[] $actionRows
     */
    private function makeCollectionFactory(array $actionRows): CampaignActionCollectionFactory
    {
        $collection = $this->createStub(CampaignActionCollection::class);
        $collection->method('addTypeFilter')->willReturnSelf();
        $collection->method('getIterator')->willReturn(new \ArrayIterator($actionRows));

        $factory = $this->createStub(CampaignActionCollectionFactory::class);
        $factory->method('create')->willReturn($collection);

        return $factory;
    }

    private function makeActionRow(int $campaignId, array $params): CampaignAction
    {
        $action = $this->createStub(CampaignAction::class);
        $action->method('getCampaignId')->willReturn($campaignId);
        $action->method('getParams')->willReturn($params);

        return $action;
    }

    public function testDecideWinnersDoesNothingWhenDisabled(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects(self::never())->method('select');

        $actionRow = $this->makeActionRow(1, ['variants' => [
            ['key' => 'a', 'weight' => 50],
            ['key' => 'b', 'weight' => 50],
        ]]);

        $calculator = new SplitWinnerCalculator(
            $this->makeConfig(enabled: false),
            $this->makeResourceConnection($connection),
            $this->makeCollectionFactory([$actionRow]),
            $this->createStub(CampaignActionResource::class),
            $this->makeOutcomeLogger([])
        );

        self::assertSame(0, $calculator->decideWinners());
    }

    public function testDecideWinnersSkipsAnAlreadyDecidedAction(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects(self::never())->method('select');

        $actionRow = $this->makeActionRow(1, [
            'variants' => [
                ['key' => 'a', 'weight' => 100],
                ['key' => 'b', 'weight' => 0],
            ],
            'winner' => 'a',
            'winner_decided_at' => '2026-01-01 00:00:00',
        ]);
        $resource = $this->createMock(CampaignActionResource::class);
        $resource->expects(self::never())->method('save');

        $calculator = new SplitWinnerCalculator(
            $this->makeConfig(enabled: true),
            $this->makeResourceConnection($connection),
            $this->makeCollectionFactory([$actionRow]),
            $resource,
            $this->makeOutcomeLogger([])
        );

        self::assertSame(0, $calculator->decideWinners());
    }

    public function testDecideWinnersSkipsWhenSampleSizeNotYetReached(): void
    {
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturnCallback(fn () => $this->makeSelect());
        // Both fetchPairs calls (sent, clicked) return under the minimum sample size.
        $connection->method('fetchPairs')->willReturn(['a' => 10, 'b' => 5]);

        $resource = $this->createMock(CampaignActionResource::class);
        $resource->expects(self::never())->method('save');

        $actionRow = $this->makeActionRow(1, ['variants' => [
            ['key' => 'a', 'weight' => 50, 'actions' => []],
            ['key' => 'b', 'weight' => 50, 'actions' => []],
        ]]);

        $calculator = new SplitWinnerCalculator(
            $this->makeConfig(enabled: true, minSampleSize: 100),
            $this->makeResourceConnection($connection),
            $this->makeCollectionFactory([$actionRow]),
            $resource,
            $this->makeOutcomeLogger([])
        );

        self::assertSame(0, $calculator->decideWinners());
    }

    public function testDecideWinnersPicksTheHigherCtrVariantAndSetsWinnerWeights(): void
    {
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturnCallback(fn () => $this->makeSelect());
        // Variant "a": 120 sent, 6 clicked -> 5% CTR. Variant "b": 150 sent, 30 clicked -> 20% CTR.
        $connection->method('fetchPairs')->willReturnOnConsecutiveCalls(
            ['a' => 120, 'b' => 150],
            ['a' => 6, 'b' => 30]
        );

        $savedParamsJson = null;
        $resource = $this->createMock(CampaignActionResource::class);
        $resource->expects(self::once())->method('save');

        $actionRow = $this->createMock(CampaignAction::class);
        $actionRow->method('getCampaignId')->willReturn(1);
        $actionRow->method('getParams')->willReturn(['variants' => [
            ['key' => 'a', 'weight' => 50, 'actions' => [['type' => 'send_email']]],
            ['key' => 'b', 'weight' => 50, 'actions' => [['type' => 'send_email']]],
        ]]);
        $actionRow->expects(self::once())->method('setParamsJson')
            ->willReturnCallback(function (string $json) use (&$savedParamsJson, $actionRow) {
                $savedParamsJson = $json;
                return $actionRow;
            });

        $calculator = new SplitWinnerCalculator(
            $this->makeConfig(enabled: true, minSampleSize: 100),
            $this->makeResourceConnection($connection),
            $this->makeCollectionFactory([$actionRow]),
            $resource,
            $this->makeOutcomeLogger([])
        );

        self::assertSame(1, $calculator->decideWinners());

        self::assertNotNull($savedParamsJson);
        $saved = json_decode($savedParamsJson, true);
        self::assertSame('b', $saved['winner']);
        self::assertArrayHasKey('winner_decided_at', $saved);

        $weightsByKey = [];
        foreach ($saved['variants'] as $variant) {
            $weightsByKey[$variant['key']] = $variant['weight'];
        }
        self::assertSame(100, $weightsByKey['b']);
        self::assertSame(0, $weightsByKey['a']);
        // The variant's own action chain is preserved, not dropped, by the weight rewrite.
        self::assertSame([['type' => 'send_email']], $saved['variants'][0]['actions']);
    }

    /**
     * @param array<string, int> $clicked
     */
    #[DataProvider('undecidedTests')]
    public function testNothingIsDecidedWithoutAClearLeader(array $clicked): void
    {
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturnCallback(fn () => $this->makeSelect());
        $connection->method('fetchPairs')->willReturnOnConsecutiveCalls(['a' => 120, 'b' => 240, 'c' => 120], $clicked);
        $resource = $this->createMock(CampaignActionResource::class);
        $resource->expects(self::never())->method('save');

        $calculator = new SplitWinnerCalculator(
            $this->makeConfig(enabled: true, minSampleSize: 100),
            $this->makeResourceConnection($connection),
            $this->makeCollectionFactory([
                $this->makeActionRow(1, ['variants' => [['key' => 'a'], ['key' => 'b'], ['key' => 'c']]]),
            ]),
            $resource,
            $this->makeOutcomeLogger([])
        );

        self::assertSame(0, $calculator->decideWinners());
    }

    /**
     * @return array<string, array{array<string, int>}>
     */
    public static function undecidedTests(): array
    {
        return [
            'nobody clicked' => [[]],
            'the same share clicked' => [['a' => 6, 'b' => 12, 'c' => 1]],
        ];
    }

    public function testDecideWinnersSkipsASingleVariantSplit(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects(self::never())->method('select');

        $resource = $this->createMock(CampaignActionResource::class);
        $resource->expects(self::never())->method('save');

        $actionRow = $this->makeActionRow(1, ['variants' => [
            ['key' => 'a', 'weight' => 100],
        ]]);

        $calculator = new SplitWinnerCalculator(
            $this->makeConfig(enabled: true),
            $this->makeResourceConnection($connection),
            $this->makeCollectionFactory([$actionRow]),
            $resource,
            $this->makeOutcomeLogger([])
        );

        self::assertSame(0, $calculator->decideWinners());
    }

    public function testDecideWinnersSkipsWhenFewerThanTwoVariantsHaveAUsableKey(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects(self::never())->method('select');

        $resource = $this->createMock(CampaignActionResource::class);
        $resource->expects(self::never())->method('save');

        // Two variant entries, but only one has a real, non-empty string key - the same
        // "nothing to compare" outcome as a genuinely single-variant split, reached via a
        // different malformed-data path (an admin-edited variant missing its own key, not just
        // too few variants overall).
        $actionRow = $this->makeActionRow(1, ['variants' => [
            ['key' => 'a', 'weight' => 50],
            ['weight' => 50],
        ]]);

        $calculator = new SplitWinnerCalculator(
            $this->makeConfig(enabled: true),
            $this->makeResourceConnection($connection),
            $this->makeCollectionFactory([$actionRow]),
            $resource,
            $this->makeOutcomeLogger([])
        );

        self::assertSame(0, $calculator->decideWinners());
    }

    public function testDecideWinnersPicksTheHigherConversionRateVariantWhenConfigured(): void
    {
        $actionRow = $this->createMock(CampaignAction::class);
        $actionRow->method('getCampaignId')->willReturn(1);
        $actionRow->method('getParams')->willReturn(['variants' => [
            ['key' => 'a', 'weight' => 50, 'actions' => [['type' => 'send_email']]],
            ['key' => 'b', 'weight' => 50, 'actions' => [['type' => 'send_email']]],
        ]]);

        $savedParamsJson = null;
        $actionRow->expects(self::once())->method('setParamsJson')
            ->willReturnCallback(function (string $json) use (&$savedParamsJson, $actionRow) {
                $savedParamsJson = $json;
                return $actionRow;
            });

        $resource = $this->createMock(CampaignActionResource::class);
        $resource->expects(self::once())->method('save');

        // Variant "a": 120 sent, 10% conversion. Variant "b": 150 sent, 25% conversion.
        $outcomeLogger = $this->makeOutcomeLogger([
            ['campaign_id' => 1, 'variant' => 'a', 'sent' => 120, 'converted' => 12, 'conversion_rate' => 10.0, 'revenue' => 500.0],
            ['campaign_id' => 1, 'variant' => 'b', 'sent' => 150, 'converted' => 38, 'conversion_rate' => 25.0, 'revenue' => 300.0],
        ]);

        $calculator = new SplitWinnerCalculator(
            $this->makeConfig(enabled: true, minSampleSize: 100, metric: AbTestDecisionMetric::CONVERSION_RATE),
            $this->makeResourceConnection($this->createStub(AdapterInterface::class)),
            $this->makeCollectionFactory([$actionRow]),
            $resource,
            $outcomeLogger
        );

        self::assertSame(1, $calculator->decideWinners());

        $saved = json_decode((string) $savedParamsJson, true);
        self::assertSame('b', $saved['winner']);
    }

    public function testDecideWinnersPicksTheHigherRevenueVariantWhenConfigured(): void
    {
        $actionRow = $this->createMock(CampaignAction::class);
        $actionRow->method('getCampaignId')->willReturn(1);
        $actionRow->method('getParams')->willReturn(['variants' => [
            ['key' => 'a', 'weight' => 50, 'actions' => [['type' => 'send_email']]],
            ['key' => 'b', 'weight' => 50, 'actions' => [['type' => 'send_email']]],
        ]]);

        $savedParamsJson = null;
        $actionRow->expects(self::once())->method('setParamsJson')
            ->willReturnCallback(function (string $json) use (&$savedParamsJson, $actionRow) {
                $savedParamsJson = $json;
                return $actionRow;
            });

        $resource = $this->createMock(CampaignActionResource::class);
        $resource->expects(self::once())->method('save');

        // Variant "a" has the higher conversion rate but variant "b" brings in more revenue per
        // order - revenue mode must pick "b" even though conversion_rate mode would pick "a".
        $outcomeLogger = $this->makeOutcomeLogger([
            ['campaign_id' => 1, 'variant' => 'a', 'sent' => 120, 'converted' => 30, 'conversion_rate' => 25.0, 'revenue' => 900.0],
            ['campaign_id' => 1, 'variant' => 'b', 'sent' => 150, 'converted' => 15, 'conversion_rate' => 10.0, 'revenue' => 4500.0],
        ]);

        $calculator = new SplitWinnerCalculator(
            $this->makeConfig(enabled: true, minSampleSize: 100, metric: AbTestDecisionMetric::REVENUE),
            $this->makeResourceConnection($this->createStub(AdapterInterface::class)),
            $this->makeCollectionFactory([$actionRow]),
            $resource,
            $outcomeLogger
        );

        self::assertSame(1, $calculator->decideWinners());

        $saved = json_decode((string) $savedParamsJson, true);
        self::assertSame('b', $saved['winner']);
    }

    /**
     * The variant with more traffic brings in more in total, but less per message sent.
     */
    public function testRevenueIsComparedPerSendNotInTotal(): void
    {
        $saved = $this->decide(
            AbTestDecisionMetric::REVENUE,
            ['variants' => [['key' => 'a', 'weight' => 90], ['key' => 'b', 'weight' => 10]]],
            $this->createStub(AdapterInterface::class),
            [
                ['campaign_id' => 1, 'variant' => 'a', 'sent' => 900, 'converted' => 9, 'conversion_rate' => 1.0, 'revenue' => 900.0],
                ['campaign_id' => 1, 'variant' => 'b', 'sent' => 100, 'converted' => 5, 'conversion_rate' => 5.0, 'revenue' => 500.0],
            ]
        );

        self::assertSame('b', $saved['winner']);
    }

    public function testClickRateCountsOnlyMessagesThatWentOutSinceTheTestStarted(): void
    {
        $calls = [];
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturnCallback(
            function () use (&$calls): Select {
                return $this->makeRecordingSelect($calls);
            }
        );
        $connection->method('fetchPairs')->willReturnOnConsecutiveCalls(['a' => 100, 'b' => 100], ['a' => 20, 'b' => 25]);

        $saved = $this->decide(AbTestDecisionMetric::CTR, [
            'variants' => [['key' => 'a', 'weight' => 50], ['key' => 'b', 'weight' => 50]],
            'test_started_at' => '2026-01-02 03:04:05',
        ], $connection, []);

        self::assertSame('b', $saved['winner']);
        $sentMessages = [
            ['from', ['ml' => 'ordo_message_log'], []],
            ['where', 'ml.campaign_id = ?', 1],
            ['where', 'ml.variant IN (?)', ['a', 'b']],
            ['where', 'ml.status NOT IN (?)', ['failed', 'suppressed']],
            ['where', 'ml.status != ? OR ml.provider_message_id IS NOT NULL', 'opted_out'],
            ['group', 'ml.variant'],
            ['where', 'ml.sent_at >= ?', '2026-01-02 03:04:05'],
        ];
        self::assertSame([
            ...$sentMessages,
            ['columns', ['variant', 'sent' => 'COUNT(*)']],
            ...$sentMessages,
            ['columns', ['variant', 'clicked' => 'COUNT(DISTINCT ml.entity_id)']],
            ['joinInner', ['mle' => 'ordo_message_log_event'], 'mle.message_log_id = ml.entity_id', []],
            ['where', 'mle.event_type = ?', 'clicked'],
        ], $calls);
    }

    public function testOutcomesAreCountedSinceTheTestStarted(): void
    {
        $calls = [];
        $selects = [];
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturnCallback(
            function () use (&$calls, &$selects): Select {
                return $selects[] = $this->makeRecordingSelect($calls);
            }
        );
        $connection->method('fetchAll')->willReturn([
            ['variant' => 'a', 'sent' => '200', 'converted' => '10', 'revenue' => '100.5'],
            ['variant' => 'b', 'sent' => '100', 'converted' => '8', 'revenue' => null],
        ]);
        $params = [
            'variants' => [['key' => 'a', 'weight' => 50], ['key' => 'b', 'weight' => 50]],
            'test_started_at' => '2026-01-02 03:04:05',
        ];
        // The numbers of every send ever made, which would pick the other variant each time.
        $allTime = [
            ['campaign_id' => 1, 'variant' => 'a', 'sent' => 500, 'converted' => 400, 'conversion_rate' => 80.0, 'revenue' => 0.0],
            ['campaign_id' => 1, 'variant' => 'b', 'sent' => 500, 'converted' => 0, 'conversion_rate' => 0.0, 'revenue' => 9000.0],
        ];

        self::assertSame('b', $this->decide(AbTestDecisionMetric::CONVERSION_RATE, $params, $connection, $allTime)['winner']);
        self::assertSame([
            ['from', 'ordo_campaign_outcome_log', ['variant', 'order_id', 'sends' => 'COUNT(*)']],
            ['where', 'campaign_id = ?', 1],
            ['where', 'variant IN (?)', ['a', 'b']],
            ['where', 'is_holdout = ?', 0],
            ['where', 'sent_at >= ?', '2026-01-02 03:04:05'],
            ['group', ['variant', 'order_id']],
            ['from', ['o' => $selects[0]], [
                'variant',
                'sent' => 'SUM(o.sends)',
                'converted' => 'COUNT(so.entity_id)',
                'revenue' => 'SUM(so.base_grand_total)',
            ]],
            [
                'joinLeft',
                ['so' => 'sales_order'],
                "so.entity_id = o.order_id AND (so.state IS NULL OR so.state != 'canceled')",
                [],
            ],
            ['group', 'o.variant'],
        ], $calls);
        self::assertSame('a', $this->decide(AbTestDecisionMetric::REVENUE, $params, $connection, $allTime)['winner']);
    }

    /**
     * @return array<string, array{array<string, int>, array<string, int>, int, ?string}>
     */
    public static function missingRowCases(): array
    {
        return [
            'no clicks at all is 0%, not less' => [['a' => 100, 'b' => 100], ['b' => 0], 100, null],
            'no clicks at all is 0%, not more' => [['a' => 100, 'b' => 100], ['a' => 0], 100, null],
            'nothing sent is below the minimum' => [['a' => 100], ['a' => 5], 1, null],
            'nothing sent and no minimum' => [['b' => 100], ['b' => 5], 0, 'b'],
        ];
    }

    /**
     * @param array<string, int> $sent
     * @param array<string, int> $clicked
     */
    #[DataProvider('missingRowCases')]
    public function testAVariantMissingFromTheResultsCountsAsZero(
        array $sent,
        array $clicked,
        int $minSampleSize,
        ?string $winner
    ): void {
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturnCallback(fn (): Select => $this->makeSelect());
        $connection->method('fetchPairs')->willReturnOnConsecutiveCalls($sent, $clicked);

        $saved = $this->decide(
            AbTestDecisionMetric::CTR,
            ['variants' => [['key' => 'a', 'weight' => 50], ['key' => 'b', 'weight' => 50]]],
            $connection,
            [],
            $minSampleSize
        );

        self::assertSame($winner, $saved['winner'] ?? null);
    }

    #[DataProvider('outcomeMetrics')]
    public function testAVariantMissingFromTheOutcomesCountsAsZero(string $metric): void
    {
        $params = ['variants' => [['key' => 'a', 'weight' => 50], ['key' => 'b', 'weight' => 50]]];
        $rows = [['campaign_id' => 1, 'variant' => 'b', 'sent' => 100, 'converted' => 1, 'conversion_rate' => 1.0, 'revenue' => 5.0]];
        $connection = $this->createStub(AdapterInterface::class);

        self::assertSame([], $this->decide($metric, $params, $connection, $rows, 1));
        self::assertSame('b', $this->decide($metric, $params, $connection, $rows, 0)['winner']);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function outcomeMetrics(): array
    {
        return [
            'conversion rate' => [AbTestDecisionMetric::CONVERSION_RATE],
            'revenue' => [AbTestDecisionMetric::REVENUE],
        ];
    }

    /**
     * @param list<array<int, mixed>> $calls
     */
    private function makeRecordingSelect(array &$calls): Select
    {
        $select = $this->createStub(Select::class);
        foreach (['from', 'columns', 'joinInner', 'joinLeft', 'where', 'group'] as $method) {
            $select->method($method)->willReturnCallback(
                static function (mixed ...$arguments) use (&$calls, $select, $method): Select {
                    // The stub fills in the optional arguments the caller left out.
                    $calls[] = [$method, ...array_filter($arguments, static fn (mixed $value): bool => $value !== null)];

                    return $select;
                }
            );
        }

        return $select;
    }

    /**
     * Runs one pass over a single split action and returns the params it saved.
     *
     * @param array<string, mixed> $params
     * @param array<int, array<string, mixed>> $allTimeStats
     * @return array<string, mixed>
     */
    private function decide(string $metric, array $params, AdapterInterface $connection, array $allTimeStats, int $minSampleSize = 100): array
    {
        $saved = '[]';
        $actionRow = $this->createStub(CampaignAction::class);
        $actionRow->method('getCampaignId')->willReturn(1);
        $actionRow->method('getParams')->willReturn($params);
        $actionRow->method('setParamsJson')->willReturnCallback(
            static function (string $json) use (&$saved, $actionRow): CampaignAction {
                $saved = $json;

                return $actionRow;
            }
        );

        $calculator = new SplitWinnerCalculator(
            $this->makeConfig(enabled: true, minSampleSize: $minSampleSize, metric: $metric),
            $this->makeResourceConnection($connection),
            $this->makeCollectionFactory([$actionRow]),
            $this->createStub(CampaignActionResource::class),
            $this->makeOutcomeLogger($allTimeStats)
        );
        $decided = $calculator->decideWinners();
        self::assertSame($saved === '[]' ? 0 : 1, $decided);

        return json_decode($saved, true);
    }

    public function testDecideWinnersSkipsWhenSampleSizeNotYetReachedUnderOutcomeMetric(): void
    {
        $actionRow = $this->makeActionRow(1, ['variants' => [
            ['key' => 'a', 'weight' => 50, 'actions' => []],
            ['key' => 'b', 'weight' => 50, 'actions' => []],
        ]]);

        $resource = $this->createMock(CampaignActionResource::class);
        $resource->expects(self::never())->method('save');

        // Both variants under the minimum sample size of 100.
        $outcomeLogger = $this->makeOutcomeLogger([
            ['campaign_id' => 1, 'variant' => 'a', 'sent' => 10, 'converted' => 1, 'conversion_rate' => 10.0, 'revenue' => 50.0],
            ['campaign_id' => 1, 'variant' => 'b', 'sent' => 5, 'converted' => 1, 'conversion_rate' => 20.0, 'revenue' => 80.0],
        ]);

        $calculator = new SplitWinnerCalculator(
            $this->makeConfig(enabled: true, minSampleSize: 100, metric: AbTestDecisionMetric::CONVERSION_RATE),
            $this->makeResourceConnection($this->createStub(AdapterInterface::class)),
            $this->makeCollectionFactory([$actionRow]),
            $resource,
            $outcomeLogger
        );

        self::assertSame(0, $calculator->decideWinners());
    }
}
