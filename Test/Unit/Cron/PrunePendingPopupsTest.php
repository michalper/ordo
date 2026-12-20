<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Cron;

use Ordo\Automation\Cron\PrunePendingPopups;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class PrunePendingPopupsTest extends TestCase
{
    use MakesCronRunLoggerTrait;
    use MakesBatchedRowDeleterTrait;

    public function testExecuteDeletesDeliveredAndExpiredRowsInBatchesAndLogs(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')
            ->with('Ordo_Automation: pruned 3 delivered and 2 expired-undelivered pending popups.');

        (new PrunePendingPopups($this->makeBatchedRowDeleter([3, 2], 99), $this->makeCronRunLogger($logger)))
            ->execute();

        self::assertCount(2, $this->deleteCalls);

        [$table, $where, $deadline] = $this->deleteCalls[0];
        self::assertSame('ordo_pending_popup', $table);
        self::assertSame([0, 'delivered_at < ?'], array_keys($where));
        self::assertSame('delivered_at IS NOT NULL', $where[0]);
        self::assertDateNear(strtotime('-24 hours'), $where['delivered_at < ?']);
        self::assertSame(99, $deadline);

        [$table, $where, $deadline] = $this->deleteCalls[1];
        self::assertSame('ordo_pending_popup', $table);
        self::assertSame([0, 1, 'expires_at < ?'], array_keys($where));
        self::assertSame('delivered_at IS NULL', $where[0]);
        self::assertSame('expires_at IS NOT NULL', $where[1]);
        self::assertDateNear(time(), $where['expires_at < ?']);
        self::assertSame(99, $deadline);
    }
}
