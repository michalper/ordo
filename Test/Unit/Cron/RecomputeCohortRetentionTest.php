<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Cron;

use Ordo\Automation\Cron\RecomputeCohortRetention;
use Ordo\Automation\Model\CohortRetention\CohortRetentionTableBuilder;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class RecomputeCohortRetentionTest extends TestCase
{
    use MakesCronRunLoggerTrait;

    public function testExecuteRebuildsTheTableAndLogsTheRowCount(): void
    {
        $builder = $this->createMock(CohortRetentionTableBuilder::class);
        $builder->expects(self::once())->method('rebuild')->willReturn(484);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')->with(
            'Ordo_Automation: rebuilt 484 cohort retention row(s).'
        );

        (new RecomputeCohortRetention($builder, $this->makeCronRunLogger($logger)))->execute();
    }
}
