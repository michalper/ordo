<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Cron;

use Ordo\Automation\Cron\PruneVisitorTags;
use Ordo\Automation\Helper\Config;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class PruneVisitorTagsTest extends TestCase
{
    use MakesCronRunLoggerTrait;
    use MakesBatchedRowDeleterTrait;

    public function testExecuteDeletesTagsAddedBeforeTheRetentionInBatchesAndLogs(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('getVisitorTagRetentionDays')->willReturn(90);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')
            ->with('Ordo_Automation: pruned 12 anonymous visitor tags older than 90 days.');

        (new PruneVisitorTags($config, $this->makeBatchedRowDeleter([12]), $this->makeCronRunLogger($logger)))
            ->execute();

        [$table, $where, $deadline] = $this->deleteCalls[0];
        self::assertSame('ordo_visitor_tag', $table);
        self::assertSame(['added_at < ?'], array_keys($where));
        self::assertDateNear(strtotime('-90 days'), $where['added_at < ?']);
        self::assertSame(1234, $deadline);
    }
}
