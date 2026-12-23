<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Catalog\Api\Data\ProductInterfaceFactory;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\CatalogInventory\Api\StockRegistryInterface;
use Magento\CatalogInventory\Model\Indexer\Stock\Processor;
use Magento\CatalogInventory\Model\StockRegistryStorage;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\ObjectManagerInterface;
use Magento\Store\Model\StoreManagerInterface;
use Ordo\Automation\Cron\ScanBackInStockAlerts;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\PriceWatch\GuestPriceWatchNotifier;
use Ordo\Automation\Model\PriceWatch\PriceWatchSubscription;
use Ordo\Automation\Model\PriceWatch\PriceWatchSubscriptionManager;
use PHPUnit\Framework\TestCase;

/**
 * Real products and real stock: a mocked product hides that the scan's own products know nothing
 * about their stock. Everything lives in one transaction that is rolled back; no email is sent.
 *
 * Run from the Magento root: vendor/bin/phpunit --bootstrap app/bootstrap.php
 * vendor/michalper/ordo/Test/Integration/BackInStockFollowsRealStockTest.php
 */
class BackInStockFollowsRealStockTest extends TestCase
{
    private static ObjectManagerInterface $objectManager;

    /** @var list<string> */
    private array $notified = [];

    public static function setUpBeforeClass(): void
    {
        require_once BP . '/app/bootstrap.php';
        self::$objectManager = Bootstrap::create(BP, $_SERVER)->getObjectManager();
        self::$objectManager->get(State::class)->setAreaCode('crontab');
    }

    protected function setUp(): void
    {
        $resource = self::$objectManager->get(ResourceConnection::class);
        $resource->getConnection()->beginTransaction();
        $resource->getConnection()->delete($resource->getTableName('ordo_price_watch_subscription'));
    }

    protected function tearDown(): void
    {
        self::$objectManager->get(ResourceConnection::class)->getConnection()->rollBack();
    }

    public function testAnAlertGoesOutOnceAndOnlyAfterTheProductIsBack(): void
    {
        $sku = $this->createProductOutOfStock();
        $productId = (int) self::$objectManager->get(ProductRepositoryInterface::class)->get($sku)->getId();
        self::$objectManager->create(PriceWatchSubscriptionManager::class)->register(
            $productId,
            PriceWatchSubscription::WATCH_TYPE_BACK_IN_STOCK,
            null,
            'ordo-it-guest',
            'guest@example.com'
        );

        $this->scan();
        self::assertSame([], $this->notified);

        $this->setStock($sku, $productId, 5);
        $this->scan();
        $this->scan();
        self::assertSame(['guest@example.com'], $this->notified);
    }

    private function createProductOutOfStock(): string
    {
        $sku = uniqid('ordo-stock-');
        $product = self::$objectManager->get(ProductInterfaceFactory::class)->create();
        $product->setSku($sku)->setName($sku)->setTypeId('simple')->setAttributeSetId(4)->setPrice(10)
            ->setStatus(Status::STATUS_ENABLED);
        $product->setWebsiteIds([self::$objectManager->get(StoreManagerInterface::class)->getWebsite()->getId()]);
        $product->setStockData(['use_config_manage_stock' => 1, 'qty' => 0, 'is_in_stock' => 0]);
        $productId = (int) self::$objectManager->get(ProductRepositoryInterface::class)->save($product)->getId();
        $this->setStock($sku, $productId, 0);

        return $sku;
    }

    private function setStock(string $sku, int $productId, int $qty): void
    {
        $stockRegistry = self::$objectManager->get(StockRegistryInterface::class);
        $item = $stockRegistry->getStockItemBySku($sku);
        $item->setQty($qty)->setIsInStock($qty > 0);
        $stockRegistry->updateStockItemBySku($sku, $item);
        self::$objectManager->get(Processor::class)->getIndexer()->reindexRow($productId);
        self::$objectManager->get(StockRegistryStorage::class)->removeStockStatus($productId);
        self::$objectManager->get(ProductRepositoryInterface::class)->cleanCache();
    }

    private function scan(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isPriceWatchEnabled')->willReturn(true);
        $config->method('getPriceWatchScanBatchSize')->willReturn(100);
        $notifier = $this->createStub(GuestPriceWatchNotifier::class);
        $notifier->method('notify')->willReturnCallback(function (string $email): void {
            $this->notified[] = $email;
        });

        self::$objectManager->create(ScanBackInStockAlerts::class, [
            'config' => $config,
            'guestPriceWatchNotifier' => $notifier,
        ])->execute();
    }
}
