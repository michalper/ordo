<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Cron\Model\ConfigInterface as CronConfig;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\FlagManager;
use Magento\Framework\ObjectManagerInterface;
use Ordo\Automation\Model\Recommendation\BestSellerRanking;
use Ordo\Automation\Model\Recommendation\ProductRecommender;
use PHPUnit\Framework\TestCase;

/**
 * Real-database coverage of the precomputed best-seller ranking: the cron job registered in
 * etc/crontab.xml stores the same ranking the old per-request query produced (same tie-break),
 * Magento's flag table round-trips it, and ProductRecommender's fallback reads the stored list.
 * Runs against whatever orders the dev database holds; restores the stored ranking afterwards.
 */
class BestSellerRankingCronTest extends TestCase
{
    private const string JOB_CODE = 'ordo_automation_refresh_best_seller_ranking';

    private static ObjectManagerInterface $objectManager;

    private mixed $previousRanking = null;

    public static function setUpBeforeClass(): void
    {
        require_once BP . '/app/bootstrap.php';
        $bootstrap = Bootstrap::create(BP, $_SERVER);
        self::$objectManager = $bootstrap->getObjectManager();
    }

    protected function setUp(): void
    {
        $this->previousRanking = self::$objectManager->get(FlagManager::class)
            ->getFlagData(BestSellerRanking::FLAG_CODE);
    }

    protected function tearDown(): void
    {
        $flagManager = self::$objectManager->get(FlagManager::class);
        if ($this->previousRanking === null) {
            $flagManager->deleteFlag(BestSellerRanking::FLAG_CODE);
        } else {
            $flagManager->saveFlag(BestSellerRanking::FLAG_CODE, $this->previousRanking);
        }
    }

    public function testCronStoresTheRankingTheRecommenderFallsBackOn(): void
    {
        $flagManager = self::$objectManager->get(FlagManager::class);
        $flagManager->saveFlag(BestSellerRanking::FLAG_CODE, ['ORDO-STALE-SKU']);

        $job = self::$objectManager->get(CronConfig::class)->getJobs()['default'][self::JOB_CODE] ?? null;
        self::assertIsArray($job, 'cron job is registered in the default group');
        self::$objectManager->create($job['instance'])->{$job['method']}();

        $expected = $this->liveRanking();
        $stored = self::$objectManager->create(BestSellerRanking::class)->getRankedSkus();
        self::assertSame($expected, $stored);

        // A guest has no own purchases, so the recommendation is the head of the stored ranking.
        self::assertSame(
            array_slice($expected, 0, 4),
            self::$objectManager->create(ProductRecommender::class)->getRecommendedSkus(0, 4)
        );
    }

    /**
     * @return string[]
     */
    private function liveRanking(): array
    {
        $resource = self::$objectManager->get(ResourceConnection::class);
        $connection = $resource->getConnection();

        return array_map('strval', $connection->fetchCol(sprintf(
            "SELECT oi.sku FROM %s o INNER JOIN %s oi ON oi.order_id = o.entity_id WHERE o.state != 'canceled'"
            . ' GROUP BY oi.sku ORDER BY SUM(oi.qty_ordered) DESC, MAX(o.created_at) DESC LIMIT 200',
            $resource->getTableName('sales_order'),
            $resource->getTableName('sales_order_item')
        )));
    }
}
