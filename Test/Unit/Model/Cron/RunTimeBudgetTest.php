<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\Cron;

use Magento\Framework\Stdlib\DateTime\DateTime;
use Ordo\Automation\Model\Cron\RunTimeBudget;
use PHPUnit\Framework\TestCase;

class RunTimeBudgetTest extends TestCase
{
    public function testDeadlineIsNowPlusTheBudgetAndIsPastFromThatSecondOn(): void
    {
        $now = 1000;
        $clock = $this->createStub(DateTime::class);
        $clock->method('gmtTimestamp')->willReturnCallback(static function () use (&$now): int {
            return $now;
        });
        $budget = new RunTimeBudget($clock);

        $deadline = $budget->deadline(240);
        self::assertSame(1240, $deadline);

        $now = 1239;
        self::assertFalse($budget->isPast($deadline));
        $now = 1240;
        self::assertTrue($budget->isPast($deadline));
        $now = 1241;
        self::assertTrue($budget->isPast($deadline));
    }
}
