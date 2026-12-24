<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Catalog\Api\Data\ProductInterfaceFactory;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\ObjectManagerInterface;
use Magento\Store\Model\StoreManagerInterface;
use Ordo\Automation\Cron\ScanPriceDropAlerts;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\PriceWatch\GuestPriceWatchNotifier;
use Ordo\Automation\Model\PriceWatch\PriceWatchSubscription;
use Ordo\Automation\Model\PriceWatch\PriceWatchSubscriptionManager;
use PHPUnit\Framework\TestCase;

/**
 * A guest who watches a price on a second website is told about the price of that website, from
 * its store view. Everything lives in one transaction that is rolled back.
 *
 * Run from the Magento root: vendor/bin/phpunit --bootstrap app/bootstrap.php
 * vendor/michalper/ordo/Test/Integration/GuestPriceWatchStoreTest.php
 */
class GuestPriceWatchStoreTest extends TestCase
{
    private static ObjectManagerInterface $objectManager;

    private AdapterInterface $connection;

    private ResourceConnection $resource;

    private StoreManagerInterface $storeManager;

    public static function setUpBeforeClass(): void
    {
        require_once BP . '/app/bootstrap.php';
        self::$objectManager = Bootstrap::create(BP, $_SERVER)->getObjectManager();
        self::$objectManager->get(State::class)->setAreaCode('adminhtml');
    }

    protected function setUp(): void
    {
        $this->storeManager = self::$objectManager->get(StoreManagerInterface::class);
        $this->resource = self::$objectManager->get(ResourceConnection::class);
        $this->connection = $this->resource->getConnection();
        $this->connection->beginTransaction();
        $this->connection->delete($this->resource->getTableName('ordo_price_watch_subscription'));
    }

    protected function tearDown(): void
    {
        $this->connection->rollBack();
        $this->storeManager->reinitStores();
        $this->storeManager->setCurrentStore(null);
    }

    public function testThePriceOfTheGuestsOwnWebsiteDecides(): void
    {
        $defaultWebsiteId = (int) $this->storeManager->getDefaultStoreView()?->getWebsiteId();
        [$websiteId, $storeId] = $this->createWebsite();
        $productId = $this->createProduct();
        $this->setPrice($productId, $defaultWebsiteId, 100.0);
        $this->setPrice($productId, $websiteId, 80.0);

        $this->storeManager->setCurrentStore($storeId);
        self::$objectManager->create(PriceWatchSubscriptionManager::class)->register(
            $productId,
            PriceWatchSubscription::WATCH_TYPE_PRICE_DROP,
            null,
            'ordo-it-guest-store',
            'guest@example.com'
        );
        $this->storeManager->setCurrentStore(null);

        self::assertSame([], $this->scan(), 'Nothing changed yet.');

        $this->setPrice($productId, $defaultWebsiteId, 50.0);
        self::assertSame([], $this->scan(), 'The price of another website is not theirs.');

        $this->setPrice($productId, $websiteId, 70.0);
        self::assertSame([['guest@example.com', 80.0, 70.0, $storeId]], $this->scan());
        self::assertSame([], $this->scan(), 'One alert for one drop.');
    }

    /**
     * @return list<array{string, mixed, mixed, int|null}> email, old price, new price, store view
     */
    private function scan(): array
    {
        $config = $this->createStub(Config::class);
        $config->method('isPriceWatchEnabled')->willReturn(true);
        $config->method('getPriceWatchScanBatchSize')->willReturn(100);
        $sent = [];
        $notifier = $this->createStub(GuestPriceWatchNotifier::class);
        $notifier->method('notify')->willReturnCallback(
            static function (
                string $email,
                Product $product,
                string $watchType,
                array $payload,
                ?int $storeId = null
            ) use (&$sent): void {
                $sent[] = [$email, $payload['old_price'], $payload['new_price'], $storeId];
            }
        );

        self::$objectManager->create(ScanPriceDropAlerts::class, [
            'config' => $config,
            'guestPriceWatchNotifier' => $notifier,
        ])->execute();

        return $sent;
    }

    /**
     * @return array{int, int} website ID and store view ID
     */
    private function createWebsite(): array
    {
        $code = 'ordo_it_' . bin2hex(random_bytes(4));
        $this->connection->insert($this->resource->getTableName('store_website'), ['code' => $code, 'name' => $code]);
        $websiteId = (int) $this->connection->lastInsertId();
        $this->connection->insert($this->resource->getTableName('store_group'), [
            'website_id' => $websiteId,
            'name' => $code,
            'code' => $code,
            'root_category_id' => 2,
        ]);
        $groupId = (int) $this->connection->lastInsertId();
        $this->connection->insert($this->resource->getTableName('store'), [
            'code' => $code,
            'website_id' => $websiteId,
            'group_id' => $groupId,
            'name' => $code,
            'is_active' => 1,
        ]);
        $storeId = (int) $this->connection->lastInsertId();
        $this->connection->update(
            $this->resource->getTableName('store_group'),
            ['default_store_id' => $storeId],
            ['group_id = ?' => $groupId]
        );
        $this->storeManager->reinitStores();

        return [$websiteId, $storeId];
    }

    private function createProduct(): int
    {
        $product = self::$objectManager->get(ProductInterfaceFactory::class)->create();
        $product->setTypeId('simple')
            ->setAttributeSetId(4)
            ->setSku(uniqid('ordo-guest-watch-'))
            ->setName('Guest watch test')
            ->setPrice(100.0)
            ->setStatus(1)
            ->setVisibility(4);

        return (int) self::$objectManager->get(ProductRepositoryInterface::class)->save($product)->getId();
    }

    private function setPrice(int $productId, int $websiteId, float $price): void
    {
        $this->connection->insertOnDuplicate($this->resource->getTableName('catalog_product_index_price'), [
            'entity_id' => $productId,
            'customer_group_id' => 0,
            'website_id' => $websiteId,
            'tax_class_id' => 0,
            'price' => $price,
            'final_price' => $price,
            'min_price' => $price,
            'max_price' => $price,
        ]);
    }
}
