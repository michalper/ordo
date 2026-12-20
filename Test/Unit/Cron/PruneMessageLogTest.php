<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Cron;

use Ordo\Automation\Cron\PruneMessageLog;
use Ordo\Automation\Helper\Config;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class PruneMessageLogTest extends TestCase
{
    use MakesCronRunLoggerTrait;
    use MakesBatchedRowDeleterTrait;

    public function testExecuteDeletesRowsPastTheConfiguredRetentionInBatchesAndLogs(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('getMessageLogRetentionDays')->willReturn(180);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')
            ->with('Ordo_Automation: pruned 3 message log rows older than 180 days.');

        (new PruneMessageLog($config, $this->makeBatchedRowDeleter([3]), $this->makeCronRunLogger($logger)))->execute();

        [$table, $where, $deadline] = $this->deleteCalls[0];
        self::assertSame('ordo_message_log', $table);
        self::assertSame(['sent_at < ?'], array_keys($where));
        self::assertDateNear(strtotime('-180 days'), $where['sent_at < ?']);
        self::assertSame(1234, $deadline);
    }
}
