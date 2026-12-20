<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Cron;

use Ordo\Automation\Cron\PruneNotifications;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class PruneNotificationsTest extends TestCase
{
    use MakesCronRunLoggerTrait;
    use MakesBatchedRowDeleterTrait;

    public function testExecuteDeletesReadAndExpiredRowsInBatchesAndLogs(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')
            ->with('Ordo_Automation: pruned 4 read and 1 expired-unread notifications.');

        (new PruneNotifications($this->makeBatchedRowDeleter([4, 1], 77), $this->makeCronRunLogger($logger)))
            ->execute();

        self::assertCount(2, $this->deleteCalls);

        [$table, $where, $deadline] = $this->deleteCalls[0];
        self::assertSame('ordo_notification', $table);
        self::assertSame([0, 'read_at < ?'], array_keys($where));
        self::assertSame('read_at IS NOT NULL', $where[0]);
        self::assertDateNear(strtotime('-24 hours'), $where['read_at < ?']);
        self::assertSame(77, $deadline);

        [$table, $where, $deadline] = $this->deleteCalls[1];
        self::assertSame('ordo_notification', $table);
        self::assertSame([0, 1, 'expires_at < ?'], array_keys($where));
        self::assertSame('read_at IS NULL', $where[0]);
        self::assertSame('expires_at IS NOT NULL', $where[1]);
        self::assertDateNear(time(), $where['expires_at < ?']);
        self::assertSame(77, $deadline);
    }
}
