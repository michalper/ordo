<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\ObjectManagerInterface;
use PHPUnit\Framework\TestCase;

/**
 * After install/upgrade, the core sales_order_item table carries the sku and product_id indexes
 * this module declares (docs/adr/0112), and the purchased-SKU / purchased-category lookups use
 * them instead of scanning every order line.
 *
 * Run from the Magento root: vendor/bin/phpunit --bootstrap app/bootstrap.php
 * vendor/michalper/ordo/Test/Integration/SalesOrderItemIndexesTest.php
 */
class SalesOrderItemIndexesTest extends TestCase
{
    private static ObjectManagerInterface $objectManager;

    public static function setUpBeforeClass(): void
    {
        require_once BP . '/app/bootstrap.php';
        $bootstrap = Bootstrap::create(BP, $_SERVER);
        self::$objectManager = $bootstrap->getObjectManager();
    }

    public function testIndexesExistOnSalesOrderItem(): void
    {
        $resource = self::$objectManager->get(ResourceConnection::class);
        $connection = $resource->getConnection('sales');
        $indexes = $connection->getIndexList($resource->getTableName('sales_order_item', 'sales'));

        self::assertArrayHasKey('SALES_ORDER_ITEM_SKU', $indexes);
        self::assertSame(['sku'], $indexes['SALES_ORDER_ITEM_SKU']['COLUMNS_LIST']);
        self::assertArrayHasKey('SALES_ORDER_ITEM_PRODUCT_ID', $indexes);
        self::assertSame(['product_id'], $indexes['SALES_ORDER_ITEM_PRODUCT_ID']['COLUMNS_LIST']);
    }

    public function testSkuAndProductIdLookupsCanUseTheIndexes(): void
    {
        $resource = self::$objectManager->get(ResourceConnection::class);
        $connection = $resource->getConnection('sales');
        $table = $resource->getTableName('sales_order_item', 'sales');

        $skuPlan = $connection->fetchRow('EXPLAIN SELECT order_id FROM ' . $table . ' WHERE sku = ?', ['x']);
        self::assertStringContainsString('SALES_ORDER_ITEM_SKU', (string) $skuPlan['possible_keys']);

        $productPlan = $connection->fetchRow(
            'EXPLAIN SELECT order_id FROM ' . $table . ' WHERE product_id IN (?)',
            [1]
        );
        self::assertStringContainsString('SALES_ORDER_ITEM_PRODUCT_ID', (string) $productPlan['possible_keys']);
    }
}
