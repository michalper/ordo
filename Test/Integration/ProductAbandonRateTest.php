<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\ObjectManagerInterface;
use Ordo\Automation\Model\ProductPerformance\AbandonRateUpdater;
use Ordo\Automation\Model\ResourceModel\ProductPerformance\Grid\Collection;
use PHPUnit\Framework\TestCase;

/**
 * The abandon rate of the Product Performance report, from real events and orders to the list.
 * Everything lives in one transaction that is rolled back.
 *
 * Run from the Magento root: vendor/bin/phpunit --bootstrap app/bootstrap.php
 * vendor/michalper/ordo/Test/Integration/ProductAbandonRateTest.php
 */
class ProductAbandonRateTest extends TestCase
{
    private static ObjectManagerInterface $objectManager;

    private AdapterInterface $connection;

    private ResourceConnection $resource;

    public static function setUpBeforeClass(): void
    {
        require_once BP . '/app/bootstrap.php';
        self::$objectManager = Bootstrap::create(BP, $_SERVER)->getObjectManager();
        self::$objectManager->get(State::class)->setAreaCode('adminhtml');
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

    public function testViewsAndOrdersOfTheSameDaysAreCompared(): void
    {
        $product = $this->product();
        $this->view($product, 4, 3);
        $this->view($product, 30, 20);
        // Ten units, but one order.
        $this->order([$this->line($product, 10)], 2);
        // Too old, canceled.
        $this->order([$this->line($product)], 300);
        $this->order([$this->line($product)], 1, 'canceled');

        self::assertSame(75.0, $this->rate($product));
    }

    public function testMoreOrdersThanViewsIsNotNegative(): void
    {
        $product = $this->product();
        $this->view($product, 1, 3);
        $this->order([$this->line($product)], 1);
        $this->order([$this->line($product)], 1);

        self::assertSame(0.0, $this->rate($product));
    }

    public function testAConfigurableProductGetsTheOrdersOfItsVariants(): void
    {
        $configurable = $this->product();
        $variant = $this->product();
        $this->view($configurable, 2, 3);
        $this->order([
            ['sku' => $variant['sku'], 'product_type' => 'configurable'] + $this->line($configurable),
            $this->line($variant),
        ], 1);

        self::assertSame(50.0, $this->rate($configurable));
        self::assertNull($this->rate($variant));
    }

    public function testTheRateDisappearsWhenNobodyViewsTheProductAnyMore(): void
    {
        $product = $this->product();
        $this->view($product, 1, 1);
        self::assertSame(100.0, $this->rate($product));

        $this->connection->update(
            $this->resource->getTableName('ordo_visitor_event'),
            ['created_at' => $this->daysAgo(8)],
            ['event_key = ?' => $product['sku']]
        );
        self::assertNull($this->rate($product));
    }

    /**
     * @return array{id: int, sku: string}
     */
    private function product(): array
    {
        $sku = uniqid('ordo-abandon-');
        $this->connection->insert($this->resource->getTableName('catalog_product_entity'), [
            'sku' => $sku,
            'type_id' => 'simple',
            'attribute_set_id' => 4,
        ]);

        return ['id' => (int) $this->connection->lastInsertId(), 'sku' => $sku];
    }

    /**
     * @param array{id: int, sku: string} $product
     */
    private function view(array $product, int $times, int $daysAgo): void
    {
        for ($i = 0; $i < $times; $i++) {
            $this->connection->insert($this->resource->getTableName('ordo_visitor_event'), [
                'visitor_id' => 'ordo-abandon-test',
                'event_type' => 'product_view',
                'event_key' => $product['sku'],
                'created_at' => $this->daysAgo($daysAgo),
            ]);
        }
    }

    /**
     * @param array{id: int, sku: string} $product
     * @return array<string, int|string>
     */
    private function line(array $product, int $units = 1): array
    {
        return [
            'product_id' => $product['id'],
            'sku' => $product['sku'],
            'product_type' => 'simple',
            'qty_ordered' => $units,
        ];
    }

    /**
     * @param list<array<string, int|string>> $lines
     */
    private function order(array $lines, int $daysAgo, string $state = 'complete'): void
    {
        $this->connection->insert($this->resource->getTableName('sales_order'), [
            'state' => $state,
            'status' => $state,
            'created_at' => $this->daysAgo($daysAgo),
        ]);
        $orderId = (int) $this->connection->lastInsertId();
        foreach ($lines as $line) {
            $this->connection->insert(
                $this->resource->getTableName('sales_order_item'),
                ['order_id' => $orderId] + $line
            );
        }
    }

    private function daysAgo(int $days): string
    {
        return gmdate('Y-m-d H:i:s', time() - $days * 86400);
    }

    /**
     * @param array{id: int, sku: string} $product
     */
    private function rate(array $product): ?float
    {
        self::$objectManager->create(AbandonRateUpdater::class)->update();
        $collection = self::$objectManager->create(Collection::class);
        $collection->addFieldToFilter('entity_id', ['eq' => $product['id']]);
        $rate = $collection->getFirstItem()->getData('abandon_rate');

        return $rate === null ? null : (float) $rate;
    }
}
