<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Cron;

use Ordo\Automation\Cron\PruneScheduledCampaignActions;
use Ordo\Automation\Helper\Config;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class PruneScheduledCampaignActionsTest extends TestCase
{
    use MakesCronRunLoggerTrait;
    use MakesBatchedRowDeleterTrait;

    public function testExecuteDeletesStepsThatRanBeforeTheRetentionInBatchesAndLogs(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('getScheduledActionRetentionDays')->willReturn(90);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')
            ->with('Ordo_Automation: pruned 12 finished delayed campaign steps older than 90 days.');

        (new PruneScheduledCampaignActions($config, $this->makeBatchedRowDeleter([12]), $this->makeCronRunLogger($logger)))
            ->execute();

        [$table, $where, $deadline] = $this->deleteCalls[0];
        self::assertSame('ordo_campaign_scheduled_action', $table);
        self::assertSame(['executed_at < ?'], array_keys($where));
        self::assertDateNear(strtotime('-90 days'), $where['executed_at < ?']);
        self::assertSame(1234, $deadline);
    }
}
