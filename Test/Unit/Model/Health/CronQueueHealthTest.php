<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\Health;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Ordo\Automation\Model\Health\CronQueueHealth;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

class CronQueueHealthTest extends TestCase
{
    /** @var array<int, array{string, mixed}> */
    private array $conditions = [];

    /** @var array<int, array{mixed, mixed}> */
    private array $fromCalls = [];

    /** @var array<int, array{mixed, mixed, mixed}> */
    private array $joinCalls = [];

    /**
     * @return array<string, array{string|false, bool}>
     */
    public static function cronProvider(): array
    {
        return [
            'a recent successful Ordo job' => ['123', false],
            'none in the window' => [false, true],
        ];
    }

    #[DataProvider('cronProvider')]
    public function testCronIsStalledWhenNoOrdoJobSucceededRecently(string|false $found, bool $expected): void
    {
        $connection = $this->makeConnection();
        $connection->method('fetchOne')->willReturn($found);

        $before = time();
        $stalled = (new CronQueueHealth($this->makeResourceConnection($connection)))->isCronStalled();

        self::assertSame($expected, $stalled);
        self::assertSame(['cron_schedule', ['schedule_id']], $this->fromCalls[0]);
        self::assertSame('ordo_automation_%', $this->valueOf('job_code LIKE ?'));
        self::assertSame('success', $this->valueOf('status = ?'));
        $this->assertMinutesAgo(30, (string) $this->valueOf('finished_at >= ?'), $before);
    }

    public function testCountsOrdoQueueMessagesWaitingLongerThanFifteenMinutes(): void
    {
        $connection = $this->makeConnection();
        $connection->method('isTableExists')->willReturnMap([['queue_message_status', true]]);
        $connection->method('fetchOne')->willReturn('3');

        $before = time();
        $count = (new CronQueueHealth($this->makeResourceConnection($connection)))->countStuckQueueMessages();

        self::assertSame(3, $count);
        self::assertSame([['s' => 'queue_message_status'], ['COUNT(*)']], $this->fromCalls[0]);
        self::assertSame([['q' => 'queue'], 'q.id = s.queue_id', []], $this->joinCalls[0]);
        self::assertSame('ordo.automation.%', $this->valueOf('q.name LIKE ?'));
        self::assertSame([2, 5], $this->valueOf('s.status IN (?)'));
        $this->assertMinutesAgo(15, (string) $this->valueOf('s.updated_at < ?'), $before);
    }

    /**
     * A store without the database queue module has no such table, so nothing can be stuck in it.
     */
    public function testNoStuckMessagesWithoutTheDatabaseQueueTable(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('isTableExists')->willReturn(false);
        $connection->expects(self::never())->method('fetchOne');

        self::assertSame(
            0,
            (new CronQueueHealth($this->makeResourceConnection($connection)))->countStuckQueueMessages()
        );
    }

    private function makeConnection(): AdapterInterface&Stub
    {
        $select = $this->createStub(Select::class);
        $select->method('from')->willReturnCallback(function ($name, $columns) use ($select) {
            $this->fromCalls[] = [$name, $columns];

            return $select;
        });
        $select->method('joinInner')->willReturnCallback(function ($name, $condition, $columns) use ($select) {
            $this->joinCalls[] = [$name, $condition, $columns];

            return $select;
        });
        $select->method('where')->willReturnCallback(function (string $condition, $value = null) use ($select) {
            $this->conditions[] = [$condition, $value];

            return $select;
        });
        $select->method('limit')->willReturnSelf();

        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($select);

        return $connection;
    }

    private function makeResourceConnection(AdapterInterface $connection): ResourceConnection
    {
        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        return $resourceConnection;
    }

    private function valueOf(string $condition): mixed
    {
        foreach ($this->conditions as [$cond, $value]) {
            if ($cond === $condition) {
                return $value;
            }
        }
        self::fail("No '{$condition}' condition was added.");
    }

    private function assertMinutesAgo(int $minutes, string $utc, int $before): void
    {
        $actual = (int) strtotime($utc . ' UTC');
        self::assertGreaterThanOrEqual($before - $minutes * 60, $actual);
        self::assertLessThanOrEqual(time() - $minutes * 60, $actual);
    }
}
