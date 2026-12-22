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
 * Real-database coverage of the "purchased from category" condition: subcategories count, a
 * category whose path only looks similar does not, and neither does a canceled order. The answer
 * for one customer matches the set of customers a segment resolves. Everything runs in one
 * transaction that is rolled back.
 *
 * Run from the Magento root: vendor/bin/phpunit --bootstrap app/bootstrap.php
 * vendor/michalper/ordo/Test/Integration/PurchasedInCategoryTest.php
 */
class PurchasedInCategoryTest extends TestCase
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

    public function testMatchesTheCategoryAndItsSubcategoriesOnly(): void
    {
        $prefix = '1/ordo' . bin2hex(random_bytes(4));
        $parent = $this->category($prefix . '/7');
        $child = $this->category($prefix . '/7/8');
        $lookalike = $this->category($prefix . '/70');
        $product = $this->insert(
            'catalog_product_entity',
            ['sku' => uniqid('ordo-cat-', true), 'attribute_set_id' => 4]
        );
        $this->insert('catalog_category_product', ['category_id' => $child, 'product_id' => $product]);

        $buyer = $this->customerWithOrder($product, 'complete');
        $canceled = $this->customerWithOrder($product, 'canceled');

        $resolver = self::$objectManager->get(PurchasedProductResolver::class);

        self::assertTrue($resolver->hasPurchasedInCategory($buyer, $child));
        self::assertTrue($resolver->hasPurchasedInCategory($buyer, $parent));
        self::assertFalse($resolver->hasPurchasedInCategory($buyer, $lookalike));
        self::assertFalse($resolver->hasPurchasedInCategory($canceled, $parent));
        self::assertSame([$buyer], $resolver->getCustomerIdsWhoPurchasedInCategory($parent));
    }

    private function category(string $path): int
    {
        return $this->insert('catalog_category_entity', [
            'path' => $path,
            'position' => 1,
            'level' => 2,
            'children_count' => 0,
        ]);
    }

    private function customerWithOrder(int $productId, string $state): int
    {
        $customerId = $this->insert('customer_entity', ['email' => uniqid('category-', true) . '@example.com']);
        $orderId = $this->insert('sales_order', ['customer_id' => $customerId, 'state' => $state]);
        $this->insert('sales_order_item', ['order_id' => $orderId, 'product_id' => $productId]);

        return $customerId;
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
