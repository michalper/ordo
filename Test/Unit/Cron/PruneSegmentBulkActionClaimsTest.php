<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Cron;

use Ordo\Automation\Cron\PruneSegmentBulkActionClaims;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class PruneSegmentBulkActionClaimsTest extends TestCase
{
    use MakesCronRunLoggerTrait;
    use MakesBatchedRowDeleterTrait;

    public function testExecuteDeletesClaimsOlderThanSevenDaysInBatchesAndLogsSummary(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')
            ->with('Ordo_Automation: pruned 42 segment bulk action claim(s) older than 7 days.');

        (new PruneSegmentBulkActionClaims($this->makeBatchedRowDeleter([42]), $this->makeCronRunLogger($logger)))
            ->execute();

        [$table, $where, $deadline] = $this->deleteCalls[0];
        self::assertSame('ordo_segment_bulk_action_claim', $table);
        self::assertSame(['claimed_at < ?'], array_keys($where));
        self::assertDateNear(strtotime('-7 days'), $where['claimed_at < ?']);
        self::assertSame(1234, $deadline);
    }
}
