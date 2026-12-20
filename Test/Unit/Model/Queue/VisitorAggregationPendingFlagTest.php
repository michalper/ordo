<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\Queue;

use Magento\Framework\App\CacheInterface;
use Ordo\Automation\Model\Queue\VisitorAggregationPendingFlag;
use PHPUnit\Framework\TestCase;

class VisitorAggregationPendingFlagTest extends TestCase
{
    public function testClaimSavesTheFlagForTenMinutesWhenNotYetPending(): void
    {
        $key = 'ordo_visitor_agg_pending_' . hash('sha256', 'visitor:v1');
        $cache = $this->createMock(CacheInterface::class);
        $cache->expects(self::once())->method('load')->with($key)->willReturn(false);
        $cache->expects(self::once())->method('save')->with('1', $key, [], 600)->willReturn(true);

        self::assertTrue((new VisitorAggregationPendingFlag($cache))->claim('visitor:v1'));
        self::assertSame(600, VisitorAggregationPendingFlag::TTL_SECONDS);
    }

    public function testClaimReturnsFalseAndSavesNothingWhenAlreadyPending(): void
    {
        $cache = $this->createMock(CacheInterface::class);
        $cache->method('load')->willReturn('1');
        $cache->expects(self::never())->method('save');

        self::assertFalse((new VisitorAggregationPendingFlag($cache))->claim('customer:42'));
    }

    public function testReleaseRemovesTheSameKey(): void
    {
        $cache = $this->createMock(CacheInterface::class);
        $cache->expects(self::once())->method('remove')
            ->with('ordo_visitor_agg_pending_' . hash('sha256', 'customer:42'));

        (new VisitorAggregationPendingFlag($cache))->release('customer:42');
    }
}
