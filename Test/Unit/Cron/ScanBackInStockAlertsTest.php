<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Cron;

use Magento\Catalog\Api\Data\ProductSearchResultsInterface;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Framework\Api\SearchCriteria;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Ordo\Automation\Api\Data\CampaignTriggerInterface;
use Ordo\Automation\Cron\ScanBackInStockAlerts;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\CampaignDispatcher;
use Ordo\Automation\Model\Cron\RunTimeBudget;
use Ordo\Automation\Model\PriceWatch\GuestPriceWatchNotifier;
use Ordo\Automation\Model\PriceWatch\SalableProductReader;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class ScanBackInStockAlertsTest extends TestCase
{
    use MakesCronRunLoggerTrait;
    use MakesStoreSettingGroupsTrait;

    private function makeSelect(): Select
    {
        $select = $this->createStub(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('where')->willReturnSelf();
        $select->method('order')->willReturnSelf();
        $select->method('limit')->willReturnSelf();

        return $select;
    }

    private function makeSearchResults(array $products): ProductSearchResultsInterface
    {
        $searchResults = $this->createStub(ProductSearchResultsInterface::class);
        $searchResults->method('getItems')->willReturn($products);

        return $searchResults;
    }

    private function makeSearchCriteriaBuilder(): SearchCriteriaBuilder
    {
        $searchCriteriaBuilder = $this->createStub(SearchCriteriaBuilder::class);
        $searchCriteriaBuilder->method('addFilter')->willReturnSelf();
        $searchCriteriaBuilder->method('create')->willReturn($this->createStub(SearchCriteria::class));

        return $searchCriteriaBuilder;
    }

    private function makeCron(
        Config $config,
        ResourceConnection $resourceConnection,
        ?ProductRepositoryInterface $productRepository = null,
        ?CampaignDispatcher $dispatcher = null,
        ?LoggerInterface $logger = null,
        ?GuestPriceWatchNotifier $guestNotifier = null,
        ?RunTimeBudget $runTimeBudget = null,
        bool $inStock = true,
        ?SalableProductReader $reader = null
    ): ScanBackInStockAlerts {
        $salableProductReader = $this->createStub(SalableProductReader::class);
        $salableProductReader->method('read')->willReturnCallback(
            static fn (array $productIds): array => $inStock ? array_fill_keys($productIds, true) : []
        );

        return new ScanBackInStockAlerts(
            $config,
            $resourceConnection,
            $productRepository ?? $this->createStub(ProductRepositoryInterface::class),
            $this->makeSearchCriteriaBuilder(),
            $dispatcher ?? $this->createStub(CampaignDispatcher::class),
            $guestNotifier ?? $this->createStub(GuestPriceWatchNotifier::class),
            $this->makeCronRunLogger($logger ?? $this->createStub(LoggerInterface::class)),
            $runTimeBudget ?? $this->createStub(RunTimeBudget::class),
            $this->makeStoreSettingGroups(),
            $this->makeCustomerStoreFilter(),
            $reader ?? $salableProductReader
        );
    }

    public function testExecuteSkipsWhenDisabled(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isPriceWatchEnabled')->willReturn(false);

        $resourceConnection = $this->createMock(ResourceConnection::class);
        $resourceConnection->expects(self::never())->method('getConnection');

        $this->makeCron($config, $resourceConnection)->execute();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteDispatchesBackInStockForKnownCustomerOnRealRestock(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isPriceWatchEnabled')->willReturn(true);
        $config->method('getPriceWatchScanBatchSize')->willReturn(200);

        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->method('fetchAll')->willReturn([
            ['entity_id' => 1, 'customer_id' => 5, 'product_id' => 10, 'last_known_in_stock' => 0],
        ]);
        $connection->expects(self::once())->method('update')->willReturn(1);

        $resourceConnection = $this->createMock(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $product = $this->createStub(Product::class);
        $product->method('getId')->willReturn(10);
        $product->method('isSalable')->willReturn(true);
        $productRepository = $this->createStub(ProductRepositoryInterface::class);
        $productRepository->method('getList')->willReturn($this->makeSearchResults([$product]));

        $dispatcher = $this->createMock(CampaignDispatcher::class);
        $dispatcher->method('hasCampaignsForTrigger')->willReturn(true);
        $dispatcher->expects(self::once())->method('dispatch')->with(
            CampaignTriggerInterface::TRIGGER_BACK_IN_STOCK,
            ['customer_id' => 5, 'product_id' => 10, 'old_in_stock' => false, 'new_in_stock' => true]
        );

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')->with(self::stringContains('1 back in stock triggers'));

        $this->makeCron($config, $resourceConnection, $productRepository, $dispatcher, $logger)->execute();
    }

    /**
     * Product 10 is disabled, 11 is sold out, 12 and 13 are back. The database returns strings.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testEveryWatchInTheBatchFollowsItsOwnProduct(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isPriceWatchEnabled')->willReturn(true);
        $config->method('getPriceWatchScanBatchSize')->willReturn(200);

        $rows = [];
        $products = [];
        foreach ([1 => 10, 2 => 11, 3 => 12, 4 => 13] as $watchId => $productId) {
            $rows[] = [
                'entity_id' => (string) $watchId,
                'customer_id' => '5',
                'product_id' => (string) $productId,
                'last_known_in_stock' => '0',
            ];
            $product = $this->createStub(Product::class);
            $product->method('getId')->willReturn((string) $productId);
            $product->method('isSalable')->willReturn($productId !== 10);
            $products[] = $product;
        }
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->method('fetchAll')->willReturn($rows);
        $connection->method('update')->willReturn(1);
        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);
        $productRepository = $this->createStub(ProductRepositoryInterface::class);
        $productRepository->method('getList')->willReturn($this->makeSearchResults($products));

        $announced = [];
        $dispatcher = $this->createStub(CampaignDispatcher::class);
        $dispatcher->method('hasCampaignsForTrigger')->willReturn(true);
        $dispatcher->method('dispatch')->willReturnCallback(
            static function (string $trigger, array $context) use (&$announced): void {
                $announced[] = $context['product_id'];
            }
        );
        $reader = $this->createMock(SalableProductReader::class);
        $reader->expects(self::once())->method('read')->with(self::identicalTo([10, 11, 12, 13]))
            ->willReturn([10 => true, 12 => true, 13 => true]);

        $this->makeCron($config, $resourceConnection, $productRepository, $dispatcher, reader: $reader)->execute();

        self::assertSame([12, 13], $announced);
    }

    /**
     * A product read outside the storefront calls itself salable, whatever its stock is.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteWaitsWhileTheProductIsStillOutOfStock(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isPriceWatchEnabled')->willReturn(true);
        $config->method('getPriceWatchScanBatchSize')->willReturn(200);

        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->method('fetchAll')->willReturn([
            ['entity_id' => 1, 'customer_id' => 5, 'product_id' => 10, 'last_known_in_stock' => 0],
        ]);
        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $product = $this->createStub(Product::class);
        $product->method('getId')->willReturn(10);
        $product->method('isSalable')->willReturn(true);
        $productRepository = $this->createStub(ProductRepositoryInterface::class);
        $productRepository->method('getList')->willReturn($this->makeSearchResults([$product]));

        $dispatcher = $this->createMock(CampaignDispatcher::class);
        $dispatcher->method('hasCampaignsForTrigger')->willReturn(true);
        $dispatcher->expects(self::never())->method('dispatch');

        $this->makeCron($config, $resourceConnection, $productRepository, $dispatcher, inStock: false)->execute();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteSkipsDispatchAndOnlyUpdatesStockForGuest(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isPriceWatchEnabled')->willReturn(true);
        $config->method('getPriceWatchScanBatchSize')->willReturn(200);

        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->method('fetchAll')->willReturn([
            ['entity_id' => 1, 'customer_id' => null, 'product_id' => 10, 'last_known_in_stock' => 0],
        ]);
        $connection->expects(self::once())->method('update')->with(
            self::anything(),
            self::callback(
                static fn (array $data): bool => $data['last_known_in_stock'] === true
                    && isset($data['last_scanned_at'])
                    && !array_key_exists('notified_at', $data)
            ),
            self::anything()
        );

        $resourceConnection = $this->createMock(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $product = $this->createStub(Product::class);
        $product->method('getId')->willReturn(10);
        $product->method('isSalable')->willReturn(true);
        $productRepository = $this->createStub(ProductRepositoryInterface::class);
        $productRepository->method('getList')->willReturn($this->makeSearchResults([$product]));

        $dispatcher = $this->createMock(CampaignDispatcher::class);
        $dispatcher->method('hasCampaignsForTrigger')->willReturn(true);
        $dispatcher->expects(self::never())->method('dispatch');

        $this->makeCron($config, $resourceConnection, $productRepository, $dispatcher)->execute();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteNotifiesGuestWithCapturedEmailDirectlyOnRealRestock(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isPriceWatchEnabled')->willReturn(true);
        $config->method('getPriceWatchScanBatchSize')->willReturn(200);

        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->method('fetchAll')->willReturn([
            [
                'entity_id' => 1,
                'customer_id' => null,
                'guest_email' => 'guest@example.com',
                'product_id' => 10,
                'last_known_in_stock' => 0,
            ],
        ]);
        $connection->expects(self::once())->method('update')->willReturn(1);

        $resourceConnection = $this->createMock(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $product = $this->createStub(Product::class);
        $product->method('getId')->willReturn(10);
        $product->method('isSalable')->willReturn(true);
        $productRepository = $this->createStub(ProductRepositoryInterface::class);
        $productRepository->method('getList')->willReturn($this->makeSearchResults([$product]));

        $dispatcher = $this->createMock(CampaignDispatcher::class);
        $dispatcher->method('hasCampaignsForTrigger')->willReturn(true);
        $dispatcher->expects(self::never())->method('dispatch');

        $guestNotifier = $this->createMock(GuestPriceWatchNotifier::class);
        $guestNotifier->expects(self::once())->method('notify')->with(
            'guest@example.com',
            $product,
            CampaignTriggerInterface::TRIGGER_BACK_IN_STOCK,
            ['old_in_stock' => false, 'new_in_stock' => true]
        );

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')->with(self::stringContains('1 back in stock triggers'));

        $this->makeCron($config, $resourceConnection, $productRepository, $dispatcher, $logger, $guestNotifier)
            ->execute();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteDoesNotDispatchWhenAlreadyInStock(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isPriceWatchEnabled')->willReturn(true);
        $config->method('getPriceWatchScanBatchSize')->willReturn(200);

        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->method('fetchAll')->willReturn([
            ['entity_id' => 1, 'customer_id' => 5, 'product_id' => 10, 'last_known_in_stock' => 1],
        ]);
        // Unchanged snapshot (raw '1' vs salable true) - only the scan cursor is stamped.
        $connection->expects(self::once())->method('update')
            ->with(self::anything(), self::callback(
                static fn (array $data): bool => array_keys($data) === ['last_scanned_at']
            ), self::anything());

        $resourceConnection = $this->createMock(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $product = $this->createStub(Product::class);
        $product->method('getId')->willReturn(10);
        $product->method('isSalable')->willReturn(true);
        $productRepository = $this->createStub(ProductRepositoryInterface::class);
        $productRepository->method('getList')->willReturn($this->makeSearchResults([$product]));

        $dispatcher = $this->createMock(CampaignDispatcher::class);
        $dispatcher->method('hasCampaignsForTrigger')->willReturn(true);
        $dispatcher->expects(self::never())->method('dispatch');

        $this->makeCron($config, $resourceConnection, $productRepository, $dispatcher)->execute();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteSkipsRowWhenProductNoLongerExists(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isPriceWatchEnabled')->willReturn(true);
        $config->method('getPriceWatchScanBatchSize')->willReturn(200);

        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->method('fetchAll')->willReturn([
            ['entity_id' => 1, 'customer_id' => 5, 'product_id' => 10, 'last_known_in_stock' => 0],
        ]);
        // Still stamps the cursor - an orphaned row left unstamped would block the rotation.
        $connection->expects(self::once())->method('update')
            ->with(self::anything(), self::callback(
                static fn (array $data): bool => array_keys($data) === ['last_scanned_at']
            ), self::anything());

        $resourceConnection = $this->createMock(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $productRepository = $this->createStub(ProductRepositoryInterface::class);
        $productRepository->method('getList')->willReturn($this->makeSearchResults([]));

        $dispatcher = $this->createMock(CampaignDispatcher::class);
        $dispatcher->method('hasCampaignsForTrigger')->willReturn(true);
        $dispatcher->expects(self::never())->method('dispatch');

        $this->makeCron($config, $resourceConnection, $productRepository, $dispatcher)->execute();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteRollsBackClaimWhenDispatchThrows(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isPriceWatchEnabled')->willReturn(true);
        $config->method('getPriceWatchScanBatchSize')->willReturn(200);

        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->method('fetchAll')->willReturn([
            ['entity_id' => 1, 'customer_id' => 5, 'product_id' => 10, 'last_known_in_stock' => 0],
        ]);
        $updates = [];
        $connection->expects(self::exactly(3))->method('update')
            ->willReturnCallback(static function (string $table, array $data) use (&$updates): int {
                $updates[] = $data;
                return 1;
            });

        $resourceConnection = $this->createMock(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $product = $this->createStub(Product::class);
        $product->method('getId')->willReturn(10);
        $product->method('isSalable')->willReturn(true);
        $productRepository = $this->createStub(ProductRepositoryInterface::class);
        $productRepository->method('getList')->willReturn($this->makeSearchResults([$product]));

        $dispatcher = $this->createMock(CampaignDispatcher::class);
        $dispatcher->method('hasCampaignsForTrigger')->willReturn(true);
        $dispatcher->method('dispatch')->willThrowException(new \RuntimeException('dispatch failed'));

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error');

        $this->makeCron($config, $resourceConnection, $productRepository, $dispatcher, $logger)->execute();

        // The rollback restores the snapshot the claim overwrote, not only notified_at - otherwise
        // the next scan compares the new value against itself and never retries the alert.
        self::assertSame(['last_known_in_stock' => 0, 'notified_at' => null], $updates[1]);
    }
}
