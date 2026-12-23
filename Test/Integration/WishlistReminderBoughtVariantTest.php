<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Catalog\Api\Data\ProductInterfaceFactory;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\CustomerInterfaceFactory;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\ObjectManagerInterface;
use Magento\Store\Model\StoreManagerInterface;
use Ordo\Automation\Cron\SendWishlistAbandonmentReminders;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\CampaignDispatcher;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * Magento stores a configurable product's order line with the product's own id and the chosen
 * variant's SKU. Everything lives in one transaction that is rolled back; no campaign runs.
 *
 * Run from the Magento root: vendor/bin/phpunit --bootstrap app/bootstrap.php
 * vendor/michalper/ordo/Test/Integration/WishlistReminderBoughtVariantTest.php
 */
class WishlistReminderBoughtVariantTest extends TestCase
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
        $this->connection->delete($this->resource->getTableName('wishlist_item'));
    }

    protected function tearDown(): void
    {
        $this->connection->rollBack();
    }

    /**
     * @param string $orderLine what the customer bought since: "variant", "imported" (a line with a
     *   SKU only) or "other"
     */
    #[TestWith(['variant', 0])]
    #[TestWith(['imported', 0])]
    #[TestWith(['other', 1])]
    public function testOnlyACustomerWhoDidNotBuyTheProductIsReminded(string $orderLine, int $expectedReminders): void
    {
        $store = self::$objectManager->get(StoreManagerInterface::class)->getDefaultStoreView();
        self::assertNotNull($store);
        $storeId = (int) $store->getId();
        $customer = self::$objectManager->get(CustomerInterfaceFactory::class)->create();
        $customer->setEmail(uniqid('ordo-wishlist-', true) . '@example.com')
            ->setFirstname('Wishlist')
            ->setLastname('Variant')
            ->setWebsiteId((int) $store->getWebsiteId());
        $customerId = (int) self::$objectManager->get(CustomerRepositoryInterface::class)->save($customer)->getId();
        $sku = uniqid('ordo-wishlist-');
        $product = self::$objectManager->get(ProductInterfaceFactory::class)->create();
        $product->setTypeId('simple')->setAttributeSetId(4)->setSku($sku)->setName('Wishlist test')->setPrice(10);
        $productId = (int) self::$objectManager->get(ProductRepositoryInterface::class)->save($product)->getId();

        $wishlistId = $this->insert('wishlist', ['customer_id' => $customerId, 'shared' => 0]);
        $this->insert('wishlist_item', [
            'wishlist_id' => $wishlistId,
            'product_id' => $productId,
            'store_id' => $storeId,
            'added_at' => $this->daysAgo(5),
            'qty' => 1,
        ]);
        $orderId = $this->insert('sales_order', [
            'customer_id' => $customerId,
            'store_id' => $storeId,
            'state' => 'complete',
            'status' => 'complete',
            'created_at' => $this->daysAgo(4),
            'increment_id' => uniqid('ordo-'),
        ]);
        $this->insert('sales_order_item', ['order_id' => $orderId, 'qty_ordered' => 1] + match ($orderLine) {
            'variant' => ['product_id' => $productId, 'product_type' => 'configurable', 'sku' => $sku . '-red-M'],
            'imported' => ['product_id' => null, 'sku' => $sku],
            default => ['product_id' => $productId + 1, 'sku' => $sku . '-other'],
        });

        $config = $this->createStub(Config::class);
        $config->method('isWishlistAbandonmentEnabled')->willReturn(true);
        $config->method('getWishlistAbandonmentDelayDays')->willReturn(3);
        $config->method('getWishlistAbandonmentMaxReminders')->willReturn(1);
        $config->method('getWishlistAbandonmentMaxAgeDays')->willReturn(30);
        $dispatcher = $this->createMock(CampaignDispatcher::class);
        $dispatcher->method('hasCampaignsForTrigger')->willReturn(true);
        $dispatcher->expects(self::exactly($expectedReminders))->method('dispatch')
            ->with('wishlist_abandoned', ['customer_id' => $customerId, 'product_sku' => $sku]);

        self::$objectManager->create(SendWishlistAbandonmentReminders::class, [
            'config' => $config,
            'campaignDispatcher' => $dispatcher,
        ])->execute();
    }

    /**
     * @param array<string, mixed> $row
     */
    private function insert(string $table, array $row): int
    {
        $this->connection->insert($this->resource->getTableName($table), $row);

        return (int) $this->connection->lastInsertId();
    }

    private function daysAgo(int $days): string
    {
        return date('Y-m-d H:i:s', time() - $days * 86400);
    }
}
