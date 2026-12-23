<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\BackgroundJob;

use Ordo\Automation\Model\BackgroundJob\SenderHealthJob;
use Ordo\Automation\Model\SenderHealth\SenderHealthReport;
use PHPUnit\Framework\TestCase;

class SenderHealthJobTest extends TestCase
{
    public function testRefreshesTheReportAndSaysHowManyDomainsWereChecked(): void
    {
        $report = $this->createMock(SenderHealthReport::class);
        $report->expects(self::once())->method('refresh')->willReturn(3);

        self::assertSame('Checked 3 sender domain(s).', (new SenderHealthJob($report))->run());
    }
}
