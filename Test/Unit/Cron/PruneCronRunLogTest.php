<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Cron;

use Ordo\Automation\Cron\PruneCronRunLog;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class PruneCronRunLogTest extends TestCase
{
    use MakesCronRunLoggerTrait;
    use MakesBatchedRowDeleterTrait;

    public function testExecuteDeletesRowsOlderThanThirtyDaysInBatchesAndLogsSummary(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')
            ->with('Ordo_Automation: pruned 7 cron run log row(s) older than 30 days.');

        (new PruneCronRunLog($this->makeBatchedRowDeleter([7]), $this->makeCronRunLogger($logger)))->execute();

        self::assertCount(1, $this->deleteCalls);
        [$table, $where, $deadline] = $this->deleteCalls[0];
        self::assertSame('ordo_cron_run_log', $table);
        self::assertSame(['created_at < ?'], array_keys($where));
        self::assertDateNear(strtotime('-30 days'), $where['created_at < ?']);
        self::assertSame(1234, $deadline);
    }
}
