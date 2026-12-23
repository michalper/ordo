<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Cron\Model\ConfigInterface as CronConfig;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\ObjectManagerInterface;
use Ordo\Automation\Cron\RefreshCoPurchaseIndex;
use Ordo\Automation\Model\Recommendation\CoPurchaseIndex;
use Ordo\Automation\Model\Recommendation\ProductRecommender;
use Ordo\Automation\Model\Recommendation\SellableProductFilter;
use PHPUnit\Framework\TestCase;

/**
 * Real-database coverage of the "bought together" index: rebuilt from real order rows, read back
 * by ProductRecommender for a customer, and the cron that keeps it current is registered. Uses
 * its own SKUs and throwaway customers, and removes every row it wrote.
 */
class CoPurchaseIndexTest extends TestCase
{
    private const string PREFIX = 'ORDO-COP-TEST-';

    private static ObjectManagerInterface $objectManager;

    /** @var int[] */
    private array $orderIds = [];

    /** @var array<int, int> fixture customer number => customer_entity id */
    private array $customerIds = [];

    public static function setUpBeforeClass(): void
    {
        require_once BP . '/app/bootstrap.php';
        self::$objectManager = Bootstrap::create(BP, $_SERVER)->getObjectManager();
    }

    protected function tearDown(): void
    {
        $resource = self::$objectManager->get(ResourceConnection::class);
        $connection = $resource->getConnection();
        if ($this->orderIds !== []) {
            $connection->delete($resource->getTableName('sales_order_item'), ['order_id IN (?)' => $this->orderIds]);
            $connection->delete($resource->getTableName('sales_order'), ['entity_id IN (?)' => $this->orderIds]);
        }
        if ($this->customerIds !== []) {
            $connection->delete($resource->getTableName('customer_entity'), ['entity_id IN (?)' => $this->customerIds]);
        }
        $connection->delete($resource->getTableName('ordo_product_co_purchase'), ['sku LIKE ?' => self::PREFIX . '%']);
    }

    public function testRebuiltFromOrdersAndReadBackAsTheCustomersRecommendation(): void
    {
        $connection = self::$objectManager->get(ResourceConnection::class)->getConnection();
        // Three other buyers of the seed: two also bought "strong", one "weak"; a canceled order's
        // "canceled" never counts. The customer being recommended to bought only the seed.
        $this->placeOrder($connection, 1, ['SEED', 'STRONG']);
        $this->placeOrder($connection, 2, ['SEED']);
        $this->placeOrder($connection, 2, ['STRONG', 'WEAK']);
        $this->placeOrder($connection, 3, ['SEED', 'CANCELED'], 'canceled');
        $this->placeOrder($connection, 3, ['SEED']);
        $this->placeOrder($connection, 4, ['SEED']);

        $index = self::$objectManager->create(CoPurchaseIndex::class);
        self::assertSame(2, $index->refreshSku(self::PREFIX . 'SEED'));

        $resource = self::$objectManager->get(ResourceConnection::class);
        self::assertSame(
            [self::PREFIX . 'STRONG' => '2', self::PREFIX . 'WEAK' => '1'],
            $connection->fetchPairs(
                $connection->select()
                    ->from($resource->getTableName('ordo_product_co_purchase'), ['related_sku', 'buyers'])
                    ->where('sku = ?', self::PREFIX . 'SEED')
                    ->order('buyers DESC')
            )
        );

        // The orders above have no products behind them, so nothing may be filtered out here.
        $everythingSells = $this->createStub(SellableProductFilter::class);
        $everythingSells->method('filter')->willReturnArgument(0);
        self::assertSame(
            [self::PREFIX . 'STRONG', self::PREFIX . 'WEAK'],
            array_slice(
                self::$objectManager->create(ProductRecommender::class, ['sellableProductFilter' => $everythingSells])
                    ->getRecommendedSkus($this->customerIds[3], 2),
                0,
                2
            )
        );

        $job = self::$objectManager->get(CronConfig::class)->getJobs()
            ['ordo_recalculation']['ordo_automation_refresh_co_purchase_index'] ?? null;
        self::assertIsArray($job, 'cron job is registered in the ordo group');
        self::assertSame(RefreshCoPurchaseIndex::class, ltrim((string) $job['instance'], '\\'));
    }

    /**
     * @param string[] $skus without the test prefix
     */
    private function placeOrder(AdapterInterface $connection, int $customer, array $skus, string $state = 'complete'): void
    {
        $resource = self::$objectManager->get(ResourceConnection::class);
        if (!isset($this->customerIds[$customer])) {
            $connection->insert($resource->getTableName('customer_entity'), [
                'website_id' => 1,
                'email' => strtolower(self::PREFIX) . $customer . '-' . uniqid() . '@example.com',
                'group_id' => 1,
                'firstname' => 'Ordo',
                'lastname' => 'Test',
            ]);
            $this->customerIds[$customer] = (int) $connection->lastInsertId($resource->getTableName('customer_entity'));
        }
        $connection->insert($resource->getTableName('sales_order'), [
            'customer_id' => $this->customerIds[$customer],
            'state' => $state,
            'status' => $state,
            'increment_id' => self::PREFIX . uniqid('', true),
        ]);
        $orderId = (int) $connection->lastInsertId($resource->getTableName('sales_order'));
        $this->orderIds[] = $orderId;
        foreach ($skus as $sku) {
            $connection->insert($resource->getTableName('sales_order_item'), [
                'order_id' => $orderId,
                'sku' => self::PREFIX . $sku,
                'qty_ordered' => 1,
            ]);
        }
    }
}
