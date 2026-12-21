<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Setup\Patch\Data;

use Ordo\Automation\Model\Funnel\CompletedOrderCounter;
use Ordo\Automation\Setup\Patch\Data\BackfillFunnelCompletedOrders;
use PHPUnit\Framework\TestCase;

class BackfillFunnelCompletedOrdersTest extends TestCase
{
    public function testCountsEveryDayAlreadyInTheTableOnce(): void
    {
        $counter = $this->createMock(CompletedOrderCounter::class);
        $counter->expects(self::once())->method('recount')->with(null)->willReturn(3);
        $patch = new BackfillFunnelCompletedOrders($counter);

        self::assertSame($patch, $patch->apply());
        self::assertSame([], BackfillFunnelCompletedOrders::getDependencies());
        self::assertSame([], $patch->getAliases());
    }
}
