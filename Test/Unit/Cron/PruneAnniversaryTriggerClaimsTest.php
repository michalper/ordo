<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Cron;

use Ordo\Automation\Cron\PruneAnniversaryTriggerClaims;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class PruneAnniversaryTriggerClaimsTest extends TestCase
{
    use MakesCronRunLoggerTrait;
    use MakesBatchedRowDeleterTrait;

    public function testDeletesClaimsFromBeforeLastYearAndLogs(): void
    {
        $lastYear = (int) date('Y') - 1;
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')
            ->with(sprintf('Ordo_Automation: pruned 7 customer anniversary trigger claims from before %d.', $lastYear));

        (new PruneAnniversaryTriggerClaims($this->makeBatchedRowDeleter([7]), $this->makeCronRunLogger($logger)))
            ->execute();

        self::assertSame(
            [['ordo_customer_anniversary_trigger_claim', ['fired_year < ?' => $lastYear], 1234]],
            $this->deleteCalls
        );
    }
}
