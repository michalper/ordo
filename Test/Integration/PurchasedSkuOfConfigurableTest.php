<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\ObjectManagerInterface;
use Ordo\Automation\Model\Purchase\PurchasedProductResolver;
use PHPUnit\Framework\TestCase;

/**
 * "Purchased Product (SKU)" finds a configurable product by its own SKU, although the order line
 * carries the variant's SKU, and still finds a deleted product by the SKU on the order line - for
 * one customer and for a whole segment. Everything runs in one transaction that is rolled back.
 *
 * Run from the Magento root: vendor/bin/phpunit --bootstrap app/bootstrap.php
 * vendor/michalper/ordo/Test/Integration/PurchasedSkuOfConfigurableTest.php
 */
class PurchasedSkuOfConfigurableTest extends TestCase
{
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

    public function testFindsAConfigurableItsVariantAndADeletedProduct(): void
    {
        $sku = uniqid('ordo-shirt-');
        $variantSku = $sku . '-M-RED';
        $configurable = $this->product($sku, 'configurable');
        $variant = $this->product($variantSku, 'simple');
        $deletedSku = $sku . '-gone';

        $buyer = $this->customer();
        $order = $this->order($buyer, 'complete');
        $this->line($order, $variantSku, $configurable);
        $this->line($order, $variantSku, $variant);
        $canceled = $this->customer();
        $this->line($this->order($canceled, 'canceled'), $variantSku, $configurable);
        $buyerOfDeleted = $this->customer();
        $this->line($this->order($buyerOfDeleted, 'complete'), $deletedSku, $variant + 1000);

        $resolver = self::$objectManager->get(PurchasedProductResolver::class);

        foreach ([[$sku, $buyer], [$variantSku, $buyer], [$deletedSku, $buyerOfDeleted]] as [$searched, $expected]) {
            self::assertSame([$expected], $resolver->getCustomerIdsWhoPurchasedSku($searched));
            foreach ([$buyer, $canceled, $buyerOfDeleted] as $customer) {
                self::assertSame($customer === $expected, $resolver->hasPurchasedSku($customer, $searched));
            }
        }
        self::assertSame([], $resolver->getCustomerIdsWhoPurchasedSku($sku . '-unknown'));
    }

    private function product(string $sku, string $type): int
    {
        return $this->insert('catalog_product_entity', ['sku' => $sku, 'type_id' => $type, 'attribute_set_id' => 4]);
    }

    private function customer(): int
    {
        return $this->insert('customer_entity', ['email' => uniqid('sku-', true) . '@example.com']);
    }

    private function order(int $customerId, string $state): int
    {
        return $this->insert('sales_order', ['customer_id' => $customerId, 'state' => $state]);
    }

    private function line(int $orderId, string $sku, int $productId): void
    {
        $this->insert('sales_order_item', ['order_id' => $orderId, 'sku' => $sku, 'product_id' => $productId]);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function insert(string $table, array $row): int
    {
        $this->connection->insert($this->resource->getTableName($table), $row);

        return (int) $this->connection->lastInsertId();
    }
}
