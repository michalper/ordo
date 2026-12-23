<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\Segment;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Ordo\Automation\Model\Segment\AudienceSizeRecountState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class AudienceSizeRecountStateTest extends TestCase
{
    /** 2026-01-01 12:00:00 UTC */
    private const int NOW_TS = 1767268800;
    private const string NOW = '2026-01-01 12:00:00';
    private const string STALE_BEFORE = '2026-01-01 11:30:00';
    private const string FRESH_AFTER = '2026-01-01 11:55:00';

    /** @var array<int, array{0: string, 1: array<string, mixed>, 2: array<int, string>}> */
    private array $updates = [];
    private int $affectedRows = 1;
    private AdapterInterface $connection;

    public function testConstantsMatchTheDocumentedValues(): void
    {
        self::assertSame('idle', AudienceSizeRecountState::STATUS_IDLE);
        self::assertSame('queued', AudienceSizeRecountState::STATUS_QUEUED);
        self::assertSame('running', AudienceSizeRecountState::STATUS_RUNNING);
        self::assertSame(300, AudienceSizeRecountState::COOLDOWN_SECONDS);
        self::assertSame(1800, AudienceSizeRecountState::STALE_AFTER_SECONDS);
    }

    public function testRequestRecountFlipsIdleOrStaleAndNotFreshSegmentToQueued(): void
    {
        self::assertTrue($this->makeState()->requestRecount(7));

        self::assertSame([[
            'pfx_ordo_segment',
            ['audience_size_status' => 'queued', 'audience_size_requested_at' => self::NOW],
            [
                "entity_id = '7'",
                "(audience_size_status = 'idle' OR audience_size_requested_at < '" . self::STALE_BEFORE . "')",
                "(audience_size_computed_at IS NULL OR members_computed_at IS NULL OR audience_size_computed_at < '" . self::FRESH_AFTER . "')",
            ],
        ]], $this->updates);
    }

    public function testRequestRecountReturnsFalseWhenNoRowWasFlipped(): void
    {
        $this->affectedRows = 0;

        self::assertFalse($this->makeState()->requestRecount(7));
    }

    public function testClaimForCronTakesOverAQueuedSegmentButNotARunningOrFreshOne(): void
    {
        self::assertTrue($this->makeState()->claimForCron(3));

        self::assertSame([[
            'pfx_ordo_segment',
            ['audience_size_status' => 'running', 'audience_size_requested_at' => self::NOW],
            [
                "entity_id = '3'",
                "(audience_size_status <> 'running' OR audience_size_requested_at < '" . self::STALE_BEFORE . "')",
                "(audience_size_computed_at IS NULL OR members_computed_at IS NULL OR audience_size_computed_at < '" . self::FRESH_AFTER . "')",
            ],
        ]], $this->updates);
    }

    public function testClaimForCronReturnsFalseWhenNoRowWasFlipped(): void
    {
        $this->affectedRows = 0;

        self::assertFalse($this->makeState()->claimForCron(3));
    }

    public function testClaimQueuedFlipsQueuedOrStaleSegmentToRunning(): void
    {
        self::assertTrue($this->makeState()->claimQueued(5));

        self::assertSame([[
            'pfx_ordo_segment',
            ['audience_size_status' => 'running', 'audience_size_requested_at' => self::NOW],
            [
                "entity_id = '5'",
                "(audience_size_status = 'queued' OR audience_size_requested_at < '" . self::STALE_BEFORE . "')",
            ],
        ]], $this->updates);
    }

    public function testClaimQueuedReturnsFalseWhenNoRowWasFlipped(): void
    {
        $this->affectedRows = 0;

        self::assertFalse($this->makeState()->claimQueued(5));
    }

    private const string DEFINITION = '["any",[{"type":"tag","params":"{\\"tags\\":[\\"vip\\"]}"}],["1","2"]]';

    public function testTheDefinitionIsTheConditionsHowTheyAreJoinedAndTheWebsites(): void
    {
        $calls = [];

        self::assertSame(self::DEFINITION, $this->makeStateWithDefinition($calls)->getDefinition(9));
        self::assertSame([
            ['from', 'pfx_ordo_segment', ['condition_logic']],
            ['where', 'entity_id = ?', 9],
            ['forUpdate', false],
            ['from', 'pfx_ordo_segment_condition', ['type', 'params']],
            ['where', 'segment_id = ?', 9],
            ['order', ['sort_order ASC', 'entity_id ASC']],
            ['from', 'pfx_ordo_segment_website', ['website_id']],
            ['where', 'segment_id = ?', 9],
            ['order', 'website_id ASC'],
        ], $calls);
    }

    public function testStoreAndReleaseWritesEverythingInOneUpdateWithTheRowLocked(): void
    {
        $calls = [];
        $state = $this->makeStateWithDefinition($calls);

        self::assertTrue($state->storeAndRelease(9, self::DEFINITION, 42, '2026-01-01 12:00:05'));
        self::assertSame([[
            'pfx_ordo_segment',
            [
                'estimated_audience_size' => 42,
                'audience_size_computed_at' => '2026-01-01 12:00:05',
                'members_computed_at' => '2026-01-01 12:00:05',
                'audience_size_status' => 'idle',
                'audience_size_requested_at' => null,
            ],
            ["entity_id = '9'"],
        ]], $this->updates);
        self::assertSame(['begin'], $calls[0]);
        self::assertContains(['forUpdate', true], $calls);
        self::assertSame(['commit'], end($calls));
    }

    public function testStoreAndReleaseStoresNothingForAnEditedSegment(): void
    {
        $calls = [];
        $state = $this->makeStateWithDefinition($calls);

        self::assertFalse($state->storeAndRelease(9, '["all",[],[]]', 42, '2026-01-01 12:00:05'));
        self::assertSame([], $this->updates);
        self::assertSame(['commit'], end($calls));
    }

    public function testStoreAndReleaseRollsBackWhenTheDatabaseFails(): void
    {
        $calls = [];
        $state = $this->makeStateWithDefinition($calls);
        $this->connection->method('fetchAll')->willThrowException(new \RuntimeException('gone'));

        try {
            $state->storeAndRelease(9, self::DEFINITION, 42, '2026-01-01 12:00:05');
            self::fail('The error has to reach the caller.');
        } catch (\RuntimeException $e) {
            self::assertSame('gone', $e->getMessage());
        }

        self::assertSame(['rollBack'], end($calls));
        self::assertSame([], $this->updates);
    }

    /**
     * @param array<int, array<int, mixed>> $calls
     */
    private function makeStateWithDefinition(array &$calls): AudienceSizeRecountState
    {
        $select = $this->createStub(Select::class);
        foreach (['from', 'where', 'order', 'forUpdate'] as $method) {
            $select->method($method)->willReturnCallback(
                static function (mixed ...$args) use ($select, $method, &$calls): Select {
                    $args = $method === 'where' ? array_slice($args, 0, 2) : $args;
                    $calls[] = [$method, ...($method === 'from' ? array_slice($args, 0, 2) : $args)];

                    return $select;
                }
            );
        }

        $state = $this->makeState($select);
        $this->connection->method('fetchOne')->willReturn('any');
        $this->connection->method('fetchAll')->willReturn([['type' => 'tag', 'params' => '{"tags":["vip"]}']]);
        $this->connection->method('fetchCol')->willReturn(['1', '2']);
        foreach (['beginTransaction' => 'begin', 'commit' => 'commit', 'rollBack' => 'rollBack'] as $method => $name) {
            $this->connection->method($method)->willReturnCallback(
                function () use (&$calls, $name): AdapterInterface {
                    $calls[] = [$name];

                    return $this->connection;
                }
            );
        }

        return $state;
    }

    public function testReleaseSetsIdleAndClearsRequestedAt(): void
    {
        $this->makeState()->release(9);

        self::assertSame([[
            'pfx_ordo_segment',
            ['audience_size_status' => 'idle', 'audience_size_requested_at' => null],
            ["entity_id = '9'"],
        ]], $this->updates);
    }

    public function testGetStatusReadsOneRowByPrimaryKey(): void
    {
        $select = $this->createMock(Select::class);
        $select->expects(self::once())->method('from')->with(
            'pfx_ordo_segment',
            ['estimated_audience_size', 'audience_size_computed_at', 'audience_size_status', 'audience_size_requested_at']
        )->willReturnSelf();
        $select->expects(self::once())->method('where')->with('entity_id = ?', 4)->willReturnSelf();

        $state = $this->makeState($select, [
            'estimated_audience_size' => '12',
            'audience_size_computed_at' => '2026-01-01 11:00:00',
            'audience_size_status' => 'running',
            'audience_size_requested_at' => '2026-01-01 11:59:00',
        ]);

        self::assertSame(
            ['status' => 'running', 'size' => 12, 'computed_at' => '2026-01-01 11:00:00'],
            $state->getStatus(4)
        );
    }

    public function testGetStatusMapsNeverComputedColumnsToNull(): void
    {
        $state = $this->makeState(null, [
            'estimated_audience_size' => null,
            'audience_size_computed_at' => null,
            'audience_size_status' => 'idle',
            'audience_size_requested_at' => null,
        ]);

        self::assertSame(['status' => 'idle', 'size' => null, 'computed_at' => null], $state->getStatus(4));
    }

    public function testGetStatusReportsAStaleQueuedStatusAsIdle(): void
    {
        $state = $this->makeState(null, [
            'estimated_audience_size' => '3',
            'audience_size_computed_at' => '2026-01-01 10:00:00',
            'audience_size_status' => 'queued',
            'audience_size_requested_at' => '2026-01-01 11:29:59',
        ]);

        self::assertSame('idle', $state->getStatus(4)['status'] ?? null);
    }

    public function testGetStatusReturnsNullForAMissingSegment(): void
    {
        self::assertNull($this->makeState(null, false)->getStatus(4));
    }

    /**
     * @return array<string, array{0: string, 1: string|null, 2: string}>
     */
    public static function effectiveStatusProvider(): array
    {
        return [
            'idle stays idle' => ['idle', null, 'idle'],
            'fresh queued' => ['queued', '2026-01-01 11:59:00', 'queued'],
            'fresh running' => ['running', '2026-01-01 11:59:00', 'running'],
            'queued exactly at the stale boundary still counts' => ['queued', self::STALE_BEFORE, 'queued'],
            'stale queued' => ['queued', '2026-01-01 11:29:59', 'idle'],
            'stale running' => ['running', '2026-01-01 11:29:59', 'idle'],
            'queued without a timestamp' => ['queued', null, 'idle'],
            'unknown status' => ['bogus', '2026-01-01 11:59:00', 'idle'],
        ];
    }

    #[DataProvider('effectiveStatusProvider')]
    public function testEffectiveStatus(string $status, ?string $requestedAt, string $expected): void
    {
        self::assertSame($expected, $this->makeState()->effectiveStatus($status, $requestedAt));
    }

    /**
     * @param array<string, mixed>|false $row
     */
    private function makeState(?Select $select = null, array|false $row = false): AudienceSizeRecountState
    {
        $this->connection = $this->createStub(AdapterInterface::class);
        $this->connection->method('quoteInto')->willReturnCallback(
            static fn (string $text, mixed $value): string => str_replace('?', "'" . $value . "'", $text)
        );
        $this->connection->method('update')->willReturnCallback(
            function (string $table, array $data, array $where): int {
                $this->updates[] = [$table, $data, $where];

                return $this->affectedRows;
            }
        );
        $this->connection->method('select')->willReturn($select ?? $this->makeFluentSelect());
        $this->connection->method('fetchRow')->willReturn($row);

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($this->connection);
        $resourceConnection->method('getTableName')->willReturnCallback(static fn (string $name): string => 'pfx_' . $name);

        $dateTime = $this->createStub(DateTime::class);
        $dateTime->method('gmtTimestamp')->willReturn(self::NOW_TS);
        $dateTime->method('gmtDate')->willReturnCallback(
            static fn (?string $format = null, mixed $input = null): string => gmdate('Y-m-d H:i:s', $input === null ? self::NOW_TS : (int) $input)
        );

        return new AudienceSizeRecountState($resourceConnection, $dateTime);
    }

    private function makeFluentSelect(): Select
    {
        $select = $this->createStub(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('where')->willReturnSelf();

        return $select;
    }
}
