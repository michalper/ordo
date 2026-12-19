<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\BackgroundJob;

use Ordo\Automation\Model\BackgroundJob\ProductFeedRefreshJob;
use Ordo\Automation\Model\ProductFeed\ProductFeedRefresher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ProductFeedRefreshJobTest extends TestCase
{
    /**
     * @param array{generated: int, skipped: int, failed: int, totalProducts: int, errors: array<int, string>} $result
     */
    #[DataProvider('refreshResults')]
    public function testRunsTheFullRefreshAndSummarisesItsResult(array $result, string $expected): void
    {
        $refresher = $this->createMock(ProductFeedRefresher::class);
        $refresher->expects(self::once())->method('refreshAll')->willReturn($result);

        self::assertSame('product_feed_refresh', ProductFeedRefreshJob::CODE);
        self::assertSame($expected, (new ProductFeedRefreshJob($refresher))->run());
    }

    /**
     * @return array<string, array{0: array{generated: int, skipped: int, failed: int, totalProducts: int, errors: array<int, string>}, 1: string}>
     */
    public static function refreshResults(): array
    {
        return [
            'all generated' => [
                ['generated' => 2, 'skipped' => 4, 'failed' => 0, 'totalProducts' => 24003, 'errors' => []],
                'Refreshed 2 store/format feed(s): 24003 product(s) total.',
            ],
            'some failed' => [
                ['generated' => 1, 'skipped' => 0, 'failed' => 1, 'totalProducts' => 5, 'errors' => ['Default (google_merchant): boom']],
                'Refreshed 1 store/format feed(s): 5 product(s) total. 1 failed - see the run log below.',
            ],
            'all failed' => [
                ['generated' => 0, 'skipped' => 0, 'failed' => 2, 'totalProducts' => 0, 'errors' => ['a', 'b']],
                'Refreshed 0 store/format feed(s): 0 product(s) total. 2 failed - see the run log below.',
            ],
            'nothing enabled' => [
                ['generated' => 0, 'skipped' => 6, 'failed' => 0, 'totalProducts' => 0, 'errors' => []],
                'No product feed is enabled for any store - nothing was generated.',
            ],
        ];
    }
}
