<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\ObjectManagerInterface;
use Ordo\Automation\Model\ProductPerformance\PurchaseCountUpdater;
use Ordo\Automation\Setup\Patch\Data\CorrectConfigurablePurchaseCounts;
use PHPUnit\Framework\TestCase;

/**
 * One bought configurable product is one purchase, although Magento writes two order lines with the
 * variant's SKU. Runs in one transaction that is rolled back.
 *
 * Run from the Magento root: vendor/bin/phpunit --bootstrap app/bootstrap.php
 * vendor/michalper/ordo/Test/Integration/ConfigurablePurchaseCountedOnceTest.php
 */
class ConfigurablePurchaseCountedOnceTest extends TestCase
{
    private const string SKU = 'ordo-configurable-count-test';

    private static ObjectManagerInterface $objectManager;

    private ResourceConnection $resource;
    private AdapterInterface $connection;

    public static function setUpBeforeClass(): void
    {
        require_once BP . '/app/bootstrap.php';
        self::$objectManager = Bootstrap::create(BP, $_SERVER)->getObjectManager();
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

    public function testTheVariantIsCountedOnceAndOldDoubleCountsAreCorrected(): void
    {
        // Catch up first, so only the order below is new.
        self::$objectManager->create(PurchaseCountUpdater::class)->update();
        $this->connection->insert($this->resource->getTableName('sales_order'), ['state' => 'complete']);
        $orderId = (int) $this->connection->lastInsertId();
        $parentId = $this->line($orderId, 'configurable', null);
        $this->line($orderId, 'simple', $parentId);

        self::$objectManager->create(PurchaseCountUpdater::class)->update();
        self::assertSame(2, $this->purchases());

        // What an earlier version stored for this order.
        $this->connection->update(
            $this->resource->getTableName('ordo_product_performance'),
            ['purchase_count' => 4],
            ['sku = ?' => self::SKU]
        );
        self::$objectManager->create(CorrectConfigurablePurchaseCounts::class)->apply();
        self::assertSame(2, $this->purchases());
    }

    private function line(int $orderId, string $type, ?int $parentId): int
    {
        $this->connection->insert($this->resource->getTableName('sales_order_item'), [
            'order_id' => $orderId,
            'parent_item_id' => $parentId,
            'product_type' => $type,
            'sku' => self::SKU,
            'qty_ordered' => 2,
        ]);

        return (int) $this->connection->lastInsertId();
    }

    private function purchases(): int
    {
        return (int) $this->connection->fetchOne(
            $this->connection->select()
                ->from($this->resource->getTableName('ordo_product_performance'), ['purchase_count'])
                ->where('sku = ?', self::SKU)
        );
    }
}
