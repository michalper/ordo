<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\BackgroundJob;

use Ordo\Automation\Model\ProductFeed\ProductFeedRefresher;

/**
 * The Product Feed page's "Refresh Now": the same walk over every store's catalog that
 * Cron\RefreshProductFeed runs, queued instead of run inside the admin's request. Each store/format
 * attempt is still written to ordo_product_feed_run_log by the refresher itself (the grid on the
 * same page); the result kept here is only the one-line summary for the status next to the button.
 */
class ProductFeedRefreshJob implements BackgroundJobInterface
{
    public const string CODE = 'product_feed_refresh';

    public function __construct(
        private readonly ProductFeedRefresher $productFeedRefresher
    ) {
    }

    public function run(): string
    {
        $result = $this->productFeedRefresher->refreshAll();
        $failed = count($result['errors']);

        if ($result['generated'] === 0 && $failed === 0) {
            return 'No product feed is enabled for any store - nothing was generated.';
        }

        $summary = sprintf(
            'Refreshed %d store/format feed(s): %d product(s) total.',
            $result['generated'],
            $result['totalProducts']
        );

        return $failed > 0
            ? $summary . sprintf(' %d failed - see the run log below.', $failed)
            : $summary;
    }
}
