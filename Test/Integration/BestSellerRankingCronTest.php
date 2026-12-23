<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Cron\Model\ConfigInterface as CronConfig;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\ObjectManagerInterface;
use Ordo\Automation\Model\Recommendation\BestSellerRanking;
use Ordo\Automation\Model\Recommendation\ProductRecommender;
use Ordo\Automation\Model\Recommendation\SellableProductFilter;
use PHPUnit\Framework\TestCase;

/**
 * Real-database coverage of the precomputed best-seller ranking: the cron job registered in
 * etc/crontab.xml counts orders placed just before it, ranks them (newest first on a tie, canceled
 * orders left out), Magento's flag table round-trips the list, and ProductRecommender's fallback
 * reads it. Runs in one transaction that is rolled back.
 */
class BestSellerRankingCronTest extends TestCase
{
    private const string JOB_CODE = 'ordo_automation_refresh_best_seller_ranking';

    private static ObjectManagerInterface $objectManager;

    private ResourceConnection $resource;

    private AdapterInterface $connection;

    public static function setUpBeforeClass(): void
    {
        require_once BP . '/app/bootstrap.php';
        $bootstrap = Bootstrap::create(BP, $_SERVER);
        self::$objectManager = $bootstrap->getObjectManager();
    }

    protected function setUp(): void
    {
        $this->resource = self::$objectManager->get(ResourceConnection::class);
        $this->connection = $this->resource->getConnection();
        $this->connection->beginTransaction();
    }

    protected function tearDown(): void
    {
        $this->connection->rollBack();
    }

    public function testCronStoresTheRankingTheRecommenderFallsBackOn(): void
    {
        $prefix = 'ordo-best-' . bin2hex(random_bytes(6));
        // Far more units than anything else in the database, so these three lead the ranking.
        $this->orderLine($prefix . '-top', 9_000_000, 'complete');
        $this->orderLine($prefix . '-tie-older', 8_000_000, 'complete');
        $this->orderLine($prefix . '-tie-newer', 8_000_000, 'processing');
        $this->orderLine($prefix . '-canceled', 9_500_000, 'canceled');

        $job = self::$objectManager->get(CronConfig::class)->getJobs()['ordo'][self::JOB_CODE] ?? null;
        self::assertIsArray($job, 'cron job is registered in the ordo group');
        self::$objectManager->create($job['instance'])->{$job['method']}();

        $expected = [$prefix . '-top', $prefix . '-tie-newer', $prefix . '-tie-older'];
        $stored = self::$objectManager->create(BestSellerRanking::class)->getRankedSkus();
        self::assertSame($expected, array_slice($stored, 0, 3));
        self::assertNotContains($prefix . '-canceled', $stored);

        // A guest has no own purchases, so the recommendation is the head of the stored ranking.
        // The lines above have no products behind them, so nothing may be filtered out here.
        $everythingSells = $this->createStub(SellableProductFilter::class);
        $everythingSells->method('filter')->willReturnArgument(0);
        self::assertSame(
            $expected,
            self::$objectManager->create(ProductRecommender::class, ['sellableProductFilter' => $everythingSells])->getRecommendedSkus(0, 3)
        );
    }

    private function orderLine(string $sku, int $qty, string $state): void
    {
        $this->connection->insert($this->resource->getTableName('sales_order'), ['state' => $state]);
        $this->connection->insert($this->resource->getTableName('sales_order_item'), [
            'order_id' => (int) $this->connection->lastInsertId(),
            'sku' => $sku,
            'qty_ordered' => $qty,
        ]);
    }
}
