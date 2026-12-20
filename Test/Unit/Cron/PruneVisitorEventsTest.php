<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Cron;

use Ordo\Automation\Cron\PruneVisitorEvents;
use Ordo\Automation\Helper\Config;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class PruneVisitorEventsTest extends TestCase
{
    use MakesCronRunLoggerTrait;
    use MakesBatchedRowDeleterTrait;

    public function testExecuteDeletesRowsPastTheConfiguredRetentionInBatchesAndLogs(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('getTrackingRetentionDays')->willReturn(7);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')
            ->with('Ordo_Automation: pruned 5 visitor events older than 7 days.');

        (new PruneVisitorEvents($config, $this->makeBatchedRowDeleter([5]), $this->makeCronRunLogger($logger)))->execute();

        [$table, $where, $deadline] = $this->deleteCalls[0];
        self::assertSame('ordo_visitor_event', $table);
        self::assertSame(['created_at < ?'], array_keys($where));
        self::assertDateNear(strtotime('-7 days'), $where['created_at < ?']);
        self::assertSame(1234, $deadline);
    }
}
