<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\BackgroundJob;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Ordo\Automation\Model\BackgroundJob\BackgroundJobState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class BackgroundJobStateTest extends TestCase
{
    /** 2026-01-01 12:00:00 UTC */
    private const int NOW_TS = 1767268800;
    private const string NOW = '2026-01-01 12:00:00';
    private const string STALE_BEFORE = '2026-01-01 11:00:00';
    private const string COOLED_DOWN_BEFORE = '2026-01-01 11:55:00';

    /** @var array<int, array{0: string, 1: array<string, mixed>, 2: array<int, string>}> */
    private array $updates = [];

    /** @var array<int, array{0: string, 1: array<string, mixed>, 2: array<int, string>}> */
    private array $inserts = [];
    private int $affectedRows = 1;

    public function testConstantsMatchTheDocumentedValues(): void
    {
        self::assertSame('idle', BackgroundJobState::STATUS_IDLE);
        self::assertSame('queued', BackgroundJobState::STATUS_QUEUED);
        self::assertSame('running', BackgroundJobState::STATUS_RUNNING);
        self::assertSame(300, BackgroundJobState::COOLDOWN_SECONDS);
        self::assertSame(3600, BackgroundJobState::STALE_AFTER_SECONDS);
    }

    public function testRequestRunCreatesTheRowThenFlipsAnIdleOrStaleCooledDownJobToQueued(): void
    {
        self::assertTrue($this->makeState()->requestRun('some_job'));

        self::assertSame([[
            'pfx_ordo_background_job',
            ['job_code' => 'some_job', 'status' => 'idle'],
            ['job_code'],
        ]], $this->inserts);
        self::assertSame([[
            'pfx_ordo_background_job',
            ['status' => 'queued', 'requested_at' => self::NOW],
            [
                "job_code = 'some_job'",
                "(status = 'idle' OR requested_at < '" . self::STALE_BEFORE . "')",
                "(finished_at IS NULL OR finished_at < '" . self::COOLED_DOWN_BEFORE . "')",
            ],
        ]], $this->updates);
    }

    public function testRequestRunReturnsFalseWhenNoRowWasFlipped(): void
    {
        $this->affectedRows = 0;

        self::assertFalse($this->makeState()->requestRun('some_job'));
    }

    public function testClaimQueuedFlipsAQueuedOrStaleJobToRunning(): void
    {
        self::assertTrue($this->makeState()->claimQueued('some_job'));

        self::assertSame([[
            'pfx_ordo_background_job',
            ['status' => 'running', 'requested_at' => self::NOW],
            ["job_code = 'some_job'", "(status = 'queued' OR requested_at < '" . self::STALE_BEFORE . "')"],
        ]], $this->updates);
    }

    public function testClaimQueuedReturnsFalseWhenNoRowWasFlipped(): void
    {
        $this->affectedRows = 0;

        self::assertFalse($this->makeState()->claimQueued('some_job'));
    }

    public function testClaimForScheduledRunCreatesTheRowThenFlipsAnIdleOrStaleJobToRunningWithoutCooldown(): void
    {
        self::assertTrue($this->makeState()->claimForScheduledRun('some_job'));

        self::assertSame([[
            'pfx_ordo_background_job',
            ['job_code' => 'some_job', 'status' => 'idle'],
            ['job_code'],
        ]], $this->inserts);
        self::assertSame([[
            'pfx_ordo_background_job',
            ['status' => 'running', 'requested_at' => self::NOW],
            ["job_code = 'some_job'", "(status = 'idle' OR requested_at < '" . self::STALE_BEFORE . "')"],
        ]], $this->updates);
    }

    public function testClaimForScheduledRunReturnsFalseWhenTheJobIsQueuedOrRunning(): void
    {
        $this->affectedRows = 0;

        self::assertFalse($this->makeState()->claimForScheduledRun('some_job'));
    }

    public function testFinishStoresTheResultAndReleasesInOneUpdate(): void
    {
        $this->makeState()->finish('some_job', 'Did 3 things.');

        self::assertSame([[
            'pfx_ordo_background_job',
            ['status' => 'idle', 'requested_at' => null, 'finished_at' => self::NOW, 'last_result' => 'Did 3 things.'],
            ["job_code = 'some_job'"],
        ]], $this->updates);
    }

    public function testFinishCutsTheResultToTheColumnLength(): void
    {
        $this->makeState()->finish('some_job', str_repeat('é', 300));

        self::assertSame(str_repeat('é', 255), $this->updates[0][1]['last_result'] ?? null);
    }

    public function testReleaseSetsIdleWithoutRecordingARun(): void
    {
        $this->makeState()->release('some_job');

        self::assertSame([[
            'pfx_ordo_background_job',
            ['status' => 'idle', 'requested_at' => null],
            ["job_code = 'some_job'"],
        ]], $this->updates);
    }

    public function testGetStatusReadsOneRowByPrimaryKey(): void
    {
        $select = $this->createMock(Select::class);
        $select->expects(self::once())->method('from')
            ->with('pfx_ordo_background_job', ['status', 'requested_at', 'finished_at', 'last_result'])
            ->willReturnSelf();
        $select->expects(self::once())->method('where')->with('job_code = ?', 'some_job')->willReturnSelf();

        $state = $this->makeState($select, [
            'status' => 'running',
            'requested_at' => '2026-01-01 11:59:00',
            'finished_at' => '2026-01-01 10:00:00',
            'last_result' => 'Did 3 things.',
        ]);

        self::assertSame(
            ['status' => 'running', 'finished_at' => '2026-01-01 10:00:00', 'result' => 'Did 3 things.'],
            $state->getStatus('some_job')
        );
    }

    public function testGetStatusOfANeverRequestedJobIsIdleWithNothingFinished(): void
    {
        self::assertSame(
            ['status' => 'idle', 'finished_at' => null, 'result' => null],
            $this->makeState(null, false)->getStatus('some_job')
        );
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
            'stale queued' => ['queued', '2026-01-01 10:59:59', 'idle'],
            'stale running' => ['running', '2026-01-01 10:59:59', 'idle'],
            'queued without a timestamp' => ['queued', null, 'idle'],
            'unknown status' => ['bogus', '2026-01-01 11:59:00', 'idle'],
        ];
    }

    #[DataProvider('effectiveStatusProvider')]
    public function testGetStatusTreatsAStaleQueuedOrRunningJobAsIdle(string $status, ?string $requestedAt, string $expected): void
    {
        $state = $this->makeState(null, [
            'status' => $status,
            'requested_at' => $requestedAt,
            'finished_at' => null,
            'last_result' => null,
        ]);

        self::assertSame($expected, $state->getStatus('some_job')['status']);
    }

    /**
     * @param array<string, mixed>|false $row
     */
    private function makeState(?Select $select = null, array|false $row = false): BackgroundJobState
    {
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('quoteInto')->willReturnCallback(
            static fn (string $text, mixed $value): string => str_replace('?', "'" . $value . "'", $text)
        );
        $connection->method('update')->willReturnCallback(
            function (string $table, array $data, array $where): int {
                $this->updates[] = [$table, $data, $where];

                return $this->affectedRows;
            }
        );
        $connection->method('insertOnDuplicate')->willReturnCallback(
            function (string $table, array $data, array $fields): int {
                $this->inserts[] = [$table, $data, $fields];

                return 1;
            }
        );
        $connection->method('select')->willReturn($select ?? $this->makeFluentSelect());
        $connection->method('fetchRow')->willReturn($row);

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(static fn (string $name): string => 'pfx_' . $name);

        $dateTime = $this->createStub(DateTime::class);
        $dateTime->method('gmtTimestamp')->willReturn(self::NOW_TS);
        $dateTime->method('gmtDate')->willReturnCallback(
            static fn (?string $format = null, mixed $input = null): string => gmdate('Y-m-d H:i:s', $input === null ? self::NOW_TS : (int) $input)
        );

        return new BackgroundJobState($resourceConnection, $dateTime);
    }

    private function makeFluentSelect(): Select
    {
        $select = $this->createStub(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('where')->willReturnSelf();

        return $select;
    }
}
