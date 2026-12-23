<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Catalog\Api\Data\ProductInterfaceFactory;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Indexer\Product\Price as PriceIndexer;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\CustomerInterfaceFactory;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\ObjectManagerInterface;
use Magento\Store\Model\StoreManagerInterface;
use Ordo\Automation\Cron\ScanPriceDropAlerts;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\CampaignDispatcher;
use Ordo\Automation\Model\PriceWatch\PriceWatchSubscription;
use Ordo\Automation\Model\PriceWatch\PriceWatchSubscriptionManager;
use Ordo\Automation\Setup\Patch\Data\ClearWatchedPricesReadWithoutRules;
use PHPUnit\Framework\TestCase;

/**
 * A catalog price rule for one customer group is a price drop for that group's watchers only.
 * Everything lives in one transaction that is rolled back; no campaign runs.
 *
 * Run from the Magento root: vendor/bin/phpunit --bootstrap app/bootstrap.php
 * vendor/michalper/ordo/Test/Integration/PriceDropFromCatalogRuleTest.php
 */
class PriceDropFromCatalogRuleTest extends TestCase
{
    private const int GENERAL_GROUP = 1;

    private static ObjectManagerInterface $objectManager;

    private AdapterInterface $connection;

    private ResourceConnection $resource;

    private int $websiteId;

    /** @var array<int, array<string, mixed>> */
    private array $dispatched = [];

    public static function setUpBeforeClass(): void
    {
        require_once BP . '/app/bootstrap.php';
        self::$objectManager = Bootstrap::create(BP, $_SERVER)->getObjectManager();
        self::$objectManager->get(State::class)->setAreaCode('adminhtml');
    }

    protected function setUp(): void
    {
        $store = self::$objectManager->get(StoreManagerInterface::class)->getDefaultStoreView();
        self::assertNotNull($store);
        $this->websiteId = (int) $store->getWebsiteId();
        $this->resource = self::$objectManager->get(ResourceConnection::class);
        $this->connection = $this->resource->getConnection();
        $this->connection->beginTransaction();
        $this->connection->delete($this->resource->getTableName('ordo_price_watch_subscription'));
    }

    protected function tearDown(): void
    {
        $this->connection->rollBack();
    }

    public function testARuleForOneGroupAlertsOnlyThatGroupAndOnlyOnce(): void
    {
        $productId = $this->createProduct(100.0);
        $customerId = $this->createCustomer();
        $manager = self::$objectManager->create(PriceWatchSubscriptionManager::class);
        $manager->register($productId, PriceWatchSubscription::WATCH_TYPE_PRICE_DROP, $customerId, null);
        $manager->register($productId, PriceWatchSubscription::WATCH_TYPE_PRICE_DROP, null, 'ordo-it-guest');

        $this->scan();
        self::assertSame([], $this->dispatched);

        $this->applyRulePrice($productId, 50.0);
        $this->scan();
        $this->scan();

        self::assertSame(
            [['customer_id' => $customerId, 'product_id' => $productId, 'old_price' => 100.0, 'new_price' => 50.0]],
            $this->dispatched
        );
    }

    /**
     * Before the upgrade the scan stored 100, although the customer has been paying 50 for months.
     */
    public function testARuleAlreadyRunningAtTheUpgradeIsNotAnnouncedAsANewDrop(): void
    {
        $productId = $this->createProduct(100.0);
        $this->applyRulePrice($productId, 50.0);
        $this->connection->insert($this->resource->getTableName('ordo_price_watch_subscription'), [
            'customer_id' => $this->createCustomer(),
            'product_id' => $productId,
            'watch_type' => PriceWatchSubscription::WATCH_TYPE_PRICE_DROP,
            'last_known_price' => 100.0,
        ]);

        self::$objectManager->create(ClearWatchedPricesReadWithoutRules::class)->apply();
        $this->scan();
        self::assertSame([], $this->dispatched);

        $this->applyRulePrice($productId, 40.0);
        $this->scan();
        self::assertSame([[50.0, 40.0]], array_map(
            static fn (array $context): array => [$context['old_price'], $context['new_price']],
            $this->dispatched
        ));
    }

    private function scan(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isPriceWatchEnabled')->willReturn(true);
        $config->method('getPriceWatchScanBatchSize')->willReturn(100);
        $dispatcher = $this->createStub(CampaignDispatcher::class);
        $dispatcher->method('hasCampaignsForTrigger')->willReturn(true);
        $dispatcher->method('dispatch')->willReturnCallback(function (string $trigger, array $context): void {
            $this->dispatched[] = $context;
        });

        self::$objectManager->create(ScanPriceDropAlerts::class, [
            'config' => $config,
            'campaignDispatcher' => $dispatcher,
        ])->execute();
    }

    private function applyRulePrice(int $productId, float $price): void
    {
        foreach (['-1 day', 'now', '+1 day'] as $day) {
            $this->connection->insertOnDuplicate($this->resource->getTableName('catalogrule_product_price'), [
                'rule_date' => date('Y-m-d', (int) strtotime($day)),
                'customer_group_id' => self::GENERAL_GROUP,
                'product_id' => $productId,
                'rule_price' => $price,
                'website_id' => $this->websiteId,
            ]);
        }
        // Magento does this itself after a rule is applied.
        self::$objectManager->get(PriceIndexer::class)->executeRow($productId);
    }

    private function createProduct(float $price): int
    {
        $product = self::$objectManager->get(ProductInterfaceFactory::class)->create();
        $product->setTypeId('simple')
            ->setAttributeSetId(4)
            ->setSku(uniqid('ordo-price-rule-'))
            ->setName('Price rule test')
            ->setPrice($price)
            ->setStatus(1)
            ->setVisibility(4);
        $product->setWebsiteIds([$this->websiteId]);
        $product->setStockData(['use_config_manage_stock' => 1, 'qty' => 10, 'is_in_stock' => 1]);
        $productId = (int) self::$objectManager->get(ProductRepositoryInterface::class)->save($product)->getId();
        self::$objectManager->get(PriceIndexer::class)->executeRow($productId);

        return $productId;
    }

    private function createCustomer(): int
    {
        $customer = self::$objectManager->get(CustomerInterfaceFactory::class)->create();
        $customer->setEmail(uniqid('ordo-price-rule-', true) . '@example.com')
            ->setFirstname('Price')
            ->setLastname('Rule')
            ->setGroupId(self::GENERAL_GROUP)
            ->setWebsiteId($this->websiteId);

        return (int) self::$objectManager->get(CustomerRepositoryInterface::class)->save($customer)->getId();
    }
}
