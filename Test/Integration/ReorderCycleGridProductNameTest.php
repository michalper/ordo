<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\DataObject;
use Magento\Framework\ObjectManagerInterface;
use Ordo\Automation\Model\ResourceModel\ReorderCycle\Grid\CollectionFactory;
use PHPUnit\Framework\TestCase;

/**
 * The Reorder Cycles grid names each product after its newest order line, read from the real
 * sales_order_item table. Everything runs in one transaction that is rolled back.
 *
 * Run from the Magento root: vendor/bin/phpunit --bootstrap app/bootstrap.php
 * vendor/michalper/ordo/Test/Integration/ReorderCycleGridProductNameTest.php
 */
class ReorderCycleGridProductNameTest extends TestCase
{
    private static ObjectManagerInterface $objectManager;

    public static function setUpBeforeClass(): void
    {
        require_once BP . '/app/bootstrap.php';
        self::$objectManager = Bootstrap::create(BP, $_SERVER)->getObjectManager();
        self::$objectManager->get(State::class)->setAreaCode('adminhtml');
    }

    public function testShowsTheNameFromTheNewestOrderLine(): void
    {
        $resource = self::$objectManager->get(ResourceConnection::class);
        $connection = $resource->getConnection();
        $sku = 'ordo-name-' . bin2hex(random_bytes(6));
        $neverOrderedSku = $sku . '-none';

        $connection->beginTransaction();
        try {
            $connection->insert($resource->getTableName('customer_entity'), ['email' => $sku . '@example.com']);
            $customerId = (int) $connection->lastInsertId();
            $connection->insert($resource->getTableName('sales_order'), ['customer_id' => $customerId]);
            $orderId = (int) $connection->lastInsertId();
            // The older name sorts last alphabetically, so picking by name instead of by age fails.
            foreach (['Zebra blend (old name)', 'Arabica blend'] as $name) {
                $connection->insert(
                    $resource->getTableName('sales_order_item'),
                    ['order_id' => $orderId, 'sku' => $sku, 'name' => $name]
                );
            }
            foreach ([$sku, $neverOrderedSku] as $cycleSku) {
                $connection->insert($resource->getTableName('ordo_reorder_cycle'), [
                    'customer_id' => $customerId,
                    'sku' => $cycleSku,
                    'avg_interval_days' => 30,
                    'last_order_date' => '2026-12-01',
                    'next_expected_date' => '2026-12-31',
                    'orders_considered' => 2,
                ]);
            }

            $collection = self::$objectManager->get(CollectionFactory::class)->create();
            $collection->addFieldToFilter('customer_id', $customerId);
            $names = [];
            /** @var DataObject $row */
            foreach ($collection as $row) {
                $names[$row->getDataByKey('sku')] = $row->getDataByKey('product_name');
            }

            self::assertEquals([$sku => 'Arabica blend', $neverOrderedSku => null], $names);
        } finally {
            $connection->rollBack();
        }
    }
}
