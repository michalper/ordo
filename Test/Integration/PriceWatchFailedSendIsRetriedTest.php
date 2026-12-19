<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Catalog\Api\Data\ProductInterfaceFactory;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Type;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\ObjectManagerInterface;
use Magento\Framework\Registry;
use Magento\Store\Model\StoreManagerInterface;
use Ordo\Automation\Cron\ScanPriceDropAlerts;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\PriceWatch\GuestPriceWatchNotifier;
use Ordo\Automation\Model\PriceWatch\PriceWatchSubscription;
use PHPUnit\Framework\TestCase;

/**
 * Real-DB regression for the price-watch scan cron's claim rollback: when the notification send
 * failed, the rollback used to clear notified_at but keep the new price the claim had already
 * written as the row's snapshot - the next scan then saw "no change" and the alert was lost for
 * good instead of being retried.
 *
 * Run from the Magento root: vendor/bin/phpunit --bootstrap app/bootstrap.php
 * vendor/michalper/ordo/Test/Integration/PriceWatchFailedSendIsRetriedTest.php
 */
class PriceWatchFailedSendIsRetriedTest extends TestCase
{
    private const string SKU = 'ordo-it-price-watch-retry';
    private const string GUEST_EMAIL = 'ordo-it-price-watch-retry@example.com';

    private static ObjectManagerInterface $objectManager;

    private ?int $productId = null;

    public static function setUpBeforeClass(): void
    {
        require_once BP . '/app/bootstrap.php';
        $bootstrap = Bootstrap::create(BP, $_SERVER);
        self::$objectManager = $bootstrap->getObjectManager();
        self::$objectManager->get(State::class)->setAreaCode('adminhtml');
        self::$objectManager->get(Registry::class)->register('isSecureArea', true);
    }

    protected function tearDown(): void
    {
        if ($this->productId !== null) {
            $this->connection()->delete($this->table(), ['product_id = ?' => $this->productId]);
        }
        try {
            self::$objectManager->get(ProductRepositoryInterface::class)->deleteById(self::SKU);
        } catch (\Throwable) {
            // Best-effort cleanup only.
        }
    }

    public function testAFailedGuestNotificationIsRetriedOnTheNextScan(): void
    {
        $this->productId = (int) $this->createSimpleProduct(80.00)->getId();
        $this->connection()->insert($this->table(), [
            'guest_email' => self::GUEST_EMAIL,
            'product_id' => $this->productId,
            'watch_type' => PriceWatchSubscription::WATCH_TYPE_PRICE_DROP,
            'last_known_price' => 100.00,
        ]);

        $sendAttempts = 0;
        $notifier = $this->createStub(GuestPriceWatchNotifier::class);
        $notifier->method('notify')->willReturnCallback(static function () use (&$sendAttempts): void {
            $sendAttempts++;
            if ($sendAttempts === 1) {
                throw new \RuntimeException('mail transport down');
            }
        });

        $config = $this->createStub(Config::class);
        $config->method('isPriceWatchEnabled')->willReturn(true);
        $config->method('getPriceWatchScanBatchSize')->willReturn(100000);

        $cron = self::$objectManager->create(ScanPriceDropAlerts::class, [
            'config' => $config,
            'guestPriceWatchNotifier' => $notifier,
        ]);

        $cron->execute();

        $row = $this->watchRow();
        self::assertSame(1, $sendAttempts);
        self::assertNull($row['notified_at']);
        self::assertSame('100.0000', $row['last_known_price']);

        $cron->execute();

        $row = $this->watchRow();
        self::assertSame(2, $sendAttempts);
        self::assertNotNull($row['notified_at']);
        self::assertSame('80.0000', $row['last_known_price']);
    }

    private function createSimpleProduct(float $price): ProductInterface
    {
        /** @var ProductInterface $product */
        $product = self::$objectManager->get(ProductInterfaceFactory::class)->create();
        $product->setTypeId(Type::TYPE_SIMPLE);
        $product->setAttributeSetId(4);
        $product->setSku(self::SKU);
        $product->setName('Ordo Price Watch Retry Test Product');
        $product->setPrice($price);
        $product->setWebsiteIds([
            (int) self::$objectManager->get(StoreManagerInterface::class)->getWebsite()->getId(),
        ]);
        $product->setStatus(Status::STATUS_ENABLED);
        $product->setVisibility(Visibility::VISIBILITY_BOTH);
        $product->setStockData(['use_config_manage_stock' => 1, 'qty' => 100, 'is_in_stock' => 1]);

        return self::$objectManager->get(ProductRepositoryInterface::class)->save($product);
    }

    /**
     * @return array<string, mixed>
     */
    private function watchRow(): array
    {
        $row = $this->connection()->fetchRow(
            $this->connection()->select()
                ->from($this->table(), ['notified_at', 'last_known_price'])
                ->where('product_id = ?', $this->productId)
        );
        self::assertIsArray($row);

        return $row;
    }

    private function connection(): \Magento\Framework\DB\Adapter\AdapterInterface
    {
        return self::$objectManager->get(ResourceConnection::class)->getConnection();
    }

    private function table(): string
    {
        return self::$objectManager->get(ResourceConnection::class)->getTableName('ordo_price_watch_subscription');
    }
}
