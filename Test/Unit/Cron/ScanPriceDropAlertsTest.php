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
use Ordo\Automation\Cron\ScanPriceDropAlerts;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\CampaignDispatcher;
use Ordo\Automation\Model\Cron\RunTimeBudget;
use Ordo\Automation\Model\PriceWatch\GuestPriceWatchNotifier;
use Ordo\Automation\Model\PriceWatch\PriceWatchSubscription;
use Ordo\Automation\Model\PriceWatch\WatchedPriceReader;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class ScanPriceDropAlertsTest extends TestCase
{
    use MakesCronRunLoggerTrait;
    use MakesStoreSettingGroupsTrait;

    private ?float $currentPrice = null;

    /** @var array<int, array<int, array{product_id: int, customer_id: int|null, store_id: int|null}>> */
    private array $readWatches = [];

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
        ?SearchCriteriaBuilder $searchCriteriaBuilder = null,
        ?RunTimeBudget $runTimeBudget = null
    ): ScanPriceDropAlerts {
        $watchedPriceReader = $this->createStub(WatchedPriceReader::class);
        $watchedPriceReader->method('read')->willReturnCallback(function (array $watches): array {
            $this->readWatches[] = $watches;
            return $this->currentPrice === null ? [] : array_map(fn (): float => (float) $this->currentPrice, $watches);
        });

        return new ScanPriceDropAlerts(
            $config,
            $resourceConnection,
            $productRepository ?? $this->createStub(ProductRepositoryInterface::class),
            $searchCriteriaBuilder ?? $this->makeSearchCriteriaBuilder(),
            $dispatcher ?? $this->createStub(CampaignDispatcher::class),
            $guestNotifier ?? $this->createStub(GuestPriceWatchNotifier::class),
            $this->makeCronRunLogger($logger ?? $this->createStub(LoggerInterface::class)),
            $runTimeBudget ?? $this->createStub(RunTimeBudget::class),
            $this->makeStoreSettingGroups(),
            $this->makeCustomerStoreFilter(),
            $watchedPriceReader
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
    public function testExecuteDispatchesPriceDropForKnownCustomerOnRealDecrease(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isPriceWatchEnabled')->willReturn(true);
        $config->method('getPriceWatchScanBatchSize')->willReturn(200);

        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->method('quoteInto')->willReturnCallback(
            fn (string $text, $value) => str_replace('?', "'{$value}'", $text)
        );
        $connection->method('fetchAll')->willReturn([
            ['entity_id' => 1, 'customer_id' => 5, 'product_id' => 10, 'last_known_price' => '100.0000'],
        ]);
        // The claim is conditional and stamps the rotating scan cursor alongside the snapshot.
        $connection->expects(self::once())->method('update')->with(
            self::anything(),
            self::callback(
                static fn (array $data): bool => $data['last_known_price'] === 80.0
                    && isset($data['notified_at'], $data['last_scanned_at'])
            ),
            self::stringContains('notified_at IS NULL')
        )->willReturn(1);

        $resourceConnection = $this->createMock(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $product = $this->createStub(Product::class);
        $product->method('getId')->willReturn(10);
        $this->currentPrice = 80.0;
        $productRepository = $this->createStub(ProductRepositoryInterface::class);
        $productRepository->method('getList')->willReturn($this->makeSearchResults([$product]));

        $dispatcher = $this->createMock(CampaignDispatcher::class);
        $dispatcher->method('hasCampaignsForTrigger')->willReturn(true);
        $dispatcher->expects(self::once())->method('dispatch')->with(
            CampaignTriggerInterface::TRIGGER_PRICE_DROP,
            ['customer_id' => 5, 'product_id' => 10, 'old_price' => 100.0, 'new_price' => 80.0]
        );

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')->with(self::stringContains('1 price drop triggers'));

        $this->makeCron($config, $resourceConnection, $productRepository, $dispatcher, $logger)->execute();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteSkipsDispatchAndOnlyUpdatesPriceForGuest(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isPriceWatchEnabled')->willReturn(true);
        $config->method('getPriceWatchScanBatchSize')->willReturn(200);

        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->method('fetchAll')->willReturn([
            ['entity_id' => 1, 'customer_id' => null, 'product_id' => 10, 'last_known_price' => '100.0000'],
        ]);
        $connection->expects(self::once())->method('update')->with(
            self::anything(),
            self::callback(
                static fn (array $data): bool => $data['last_known_price'] === 80.0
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
        $this->currentPrice = 80.0;
        $productRepository = $this->createStub(ProductRepositoryInterface::class);
        $productRepository->method('getList')->willReturn($this->makeSearchResults([$product]));

        $dispatcher = $this->createMock(CampaignDispatcher::class);
        $dispatcher->method('hasCampaignsForTrigger')->willReturn(true);
        $dispatcher->expects(self::never())->method('dispatch');

        $this->makeCron($config, $resourceConnection, $productRepository, $dispatcher)->execute();
    }

    /**
     * A watch's very first scan has no prior snapshot to compare against - never notifiable
     * (isNotifiableChange() requires a non-null old price), but the baseline must still be
     * captured so the *next* scan has something real to compare. null !== a real price is a
     * "changed" snapshot by snapshotChanged()'s own null-guard branch, not its loose != compare.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteCapturesTheBaselineSnapshotOnAWatchsFirstScan(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isPriceWatchEnabled')->willReturn(true);
        $config->method('getPriceWatchScanBatchSize')->willReturn(200);

        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->method('fetchAll')->willReturn([
            ['entity_id' => 1, 'customer_id' => 5, 'product_id' => 10, 'last_known_price' => null],
        ]);
        $connection->expects(self::once())->method('update')->with(
            self::anything(),
            self::callback(
                static fn (array $data): bool => $data['last_known_price'] === 80.0
                    && isset($data['last_scanned_at'])
                    && !array_key_exists('notified_at', $data)
            ),
            ['entity_id IN (?)' => [1]]
        );

        $resourceConnection = $this->createMock(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $product = $this->createStub(Product::class);
        $product->method('getId')->willReturn(10);
        $this->currentPrice = 80.0;
        $productRepository = $this->createStub(ProductRepositoryInterface::class);
        $productRepository->method('getList')->willReturn($this->makeSearchResults([$product]));

        $dispatcher = $this->createMock(CampaignDispatcher::class);
        $dispatcher->method('hasCampaignsForTrigger')->willReturn(true);
        $dispatcher->expects(self::never())->method('dispatch');

        $this->makeCron($config, $resourceConnection, $productRepository, $dispatcher)->execute();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteNotifiesGuestWithCapturedEmailDirectlyOnRealDecrease(): void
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
                'store_id' => '7',
                'product_id' => 10,
                'last_known_price' => '100.0000',
            ],
        ]);
        $connection->expects(self::once())->method('update')->willReturn(1);

        $resourceConnection = $this->createMock(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $product = $this->createStub(Product::class);
        $product->method('getId')->willReturn(10);
        $this->currentPrice = 80.0;
        $productRepository = $this->createStub(ProductRepositoryInterface::class);
        $productRepository->method('getList')->willReturn($this->makeSearchResults([$product]));

        $dispatcher = $this->createMock(CampaignDispatcher::class);
        $dispatcher->method('hasCampaignsForTrigger')->willReturn(true);
        $dispatcher->expects(self::never())->method('dispatch');

        $guestNotifier = $this->createMock(GuestPriceWatchNotifier::class);
        $guestNotifier->expects(self::once())->method('notify')->with(
            'guest@example.com',
            $product,
            CampaignTriggerInterface::TRIGGER_PRICE_DROP,
            ['old_price' => 100.0, 'new_price' => 80.0],
            7
        );

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')->with(self::stringContains('1 price drop triggers'));

        $this->makeCron($config, $resourceConnection, $productRepository, $dispatcher, $logger, $guestNotifier)
            ->execute();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testACustomerGetsTheBuiltInEmailWhenNoCampaignUsesTheTrigger(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isPriceWatchEnabled')->willReturn(true);
        $config->method('getPriceWatchScanBatchSize')->willReturn(200);

        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->method('fetchAll')->willReturn([
            ['entity_id' => '1', 'customer_id' => '5', 'product_id' => '10', 'last_known_price' => '100.0000'],
        ]);
        $connection->method('update')->willReturn(1);
        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $product = $this->createStub(Product::class);
        $product->method('getId')->willReturn('10');
        $this->currentPrice = 80.0;
        $productRepository = $this->createStub(ProductRepositoryInterface::class);
        $productRepository->method('getList')->willReturn($this->makeSearchResults([$product]));

        $dispatcher = $this->createMock(CampaignDispatcher::class);
        $dispatcher->expects(self::once())->method('hasCampaignsForTrigger')
            ->with(CampaignTriggerInterface::TRIGGER_PRICE_DROP)->willReturn(false);
        $dispatcher->expects(self::never())->method('dispatch');
        $notifier = $this->createMock(GuestPriceWatchNotifier::class);
        $notifier->expects(self::once())->method('notifyCustomer')->with(
            5,
            self::identicalTo($product),
            PriceWatchSubscription::WATCH_TYPE_PRICE_DROP,
            ['old_price' => 100.0, 'new_price' => 80.0]
        );

        $this->makeCron($config, $resourceConnection, $productRepository, $dispatcher, null, $notifier)->execute();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteRollsBackClaimWhenGuestNotifyThrows(): void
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
                'last_known_price' => '100.0000',
            ],
        ]);
        // Claim, rollback, then the cursor stamp - never the "no-drop/guest" update path.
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
        $this->currentPrice = 80.0;
        $productRepository = $this->createStub(ProductRepositoryInterface::class);
        $productRepository->method('getList')->willReturn($this->makeSearchResults([$product]));

        $guestNotifier = $this->createMock(GuestPriceWatchNotifier::class);
        $guestNotifier->method('notify')->willThrowException(new \RuntimeException('send failed'));

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error');

        $this->makeCron(
            $config,
            $resourceConnection,
            $productRepository,
            $this->createStub(CampaignDispatcher::class),
            $logger,
            $guestNotifier
        )->execute();

        // The rollback restores the snapshot the claim overwrote, not only notified_at - otherwise
        // the next scan compares the new value against itself and never retries the alert.
        self::assertSame(['last_known_price' => '100.0000', 'notified_at' => null], $updates[1]);
    }

    /**
     * A product without a price in the watcher's website right now (e.g. out of stock and hidden)
     * keeps its known price, so a drop is still noticed when the product is back.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteOnlyAdvancesTheCursorWhenTheProductHasNoPriceNow(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isPriceWatchEnabled')->willReturn(true);
        $config->method('getPriceWatchScanBatchSize')->willReturn(200);

        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->method('fetchAll')->willReturn([
            ['entity_id' => '1', 'customer_id' => '5', 'product_id' => '10', 'last_known_price' => '100.0000'],
            ['entity_id' => '2', 'customer_id' => null, 'store_id' => '7', 'product_id' => '10', 'last_known_price' => '100'],
        ]);
        $connection->expects(self::once())->method('update')->with(
            self::anything(),
            self::callback(static fn (array $data): bool => array_keys($data) === ['last_scanned_at']),
            ['entity_id IN (?)' => [1, 2]]
        );

        $resourceConnection = $this->createMock(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $product = $this->createStub(Product::class);
        $product->method('getId')->willReturn(10);
        $productRepository = $this->createStub(ProductRepositoryInterface::class);
        $productRepository->method('getList')->willReturn($this->makeSearchResults([$product]));

        $dispatcher = $this->createMock(CampaignDispatcher::class);
        $dispatcher->method('hasCampaignsForTrigger')->willReturn(true);
        $dispatcher->expects(self::never())->method('dispatch');

        $this->makeCron($config, $resourceConnection, $productRepository, $dispatcher)->execute();

        self::assertSame(
            [[
                1 => ['product_id' => 10, 'customer_id' => 5, 'store_id' => null],
                2 => ['product_id' => 10, 'customer_id' => null, 'store_id' => 7],
            ]],
            $this->readWatches
        );
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteDoesNotDispatchWhenPriceHasNotDropped(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isPriceWatchEnabled')->willReturn(true);
        $config->method('getPriceWatchScanBatchSize')->willReturn(200);

        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->method('fetchAll')->willReturn([
            ['entity_id' => 1, 'customer_id' => 5, 'product_id' => 10, 'last_known_price' => '100.0000'],
        ]);

        $resourceConnection = $this->createMock(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $product = $this->createStub(Product::class);
        $product->method('getId')->willReturn(10);
        $this->currentPrice = 120.0;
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
            ['entity_id' => 1, 'customer_id' => 5, 'product_id' => 10, 'last_known_price' => '100.0000'],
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
            ['entity_id' => '1', 'customer_id' => 5, 'product_id' => 10, 'last_known_price' => '100.0000'],
        ]);
        // Claim, rollback, then the cursor stamp - never the "no-drop/guest" update path.
        $updates = [];
        $conditions = [];
        $connection->expects(self::exactly(3))->method('update')
            ->willReturnCallback(static function (string $table, array $data, mixed $where) use (&$updates, &$conditions): int {
                $updates[] = $data;
                $conditions[] = $where;
                return 1;
            });

        $resourceConnection = $this->createMock(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $product = $this->createStub(Product::class);
        $product->method('getId')->willReturn(10);
        $this->currentPrice = 80.0;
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
        self::assertSame(['last_known_price' => '100.0000', 'notified_at' => null], $updates[1]);
        self::assertSame(['entity_id IN (?)' => [1]], $conditions[1]);
        // The failed row still moves to the back of the rotation, or this run would fetch it again.
        self::assertSame(['last_scanned_at'], array_keys($updates[2]));
        self::assertSame(['entity_id IN (?)' => [1]], $conditions[2]);
    }

    /**
     * Regression: the claim UPDATE is conditional (... AND notified_at IS NULL) - a concurrent
     * overlapping run that already claimed this row reports 0 affected rows here, and this run
     * must not dispatch a second trigger for it.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteDoesNotDispatchWhenAnotherProcessAlreadyClaimedTheRow(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isPriceWatchEnabled')->willReturn(true);
        $config->method('getPriceWatchScanBatchSize')->willReturn(200);

        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->method('fetchAll')->willReturn([
            ['entity_id' => 1, 'customer_id' => 5, 'product_id' => 10, 'last_known_price' => '100.0000'],
        ]);
        // Only the failed claim attempt - never a rollback (nothing was claimed by this run).
        $connection->expects(self::once())->method('update')->willReturn(0);

        $resourceConnection = $this->createMock(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $product = $this->createStub(Product::class);
        $product->method('getId')->willReturn(10);
        $this->currentPrice = 80.0;
        $productRepository = $this->createStub(ProductRepositoryInterface::class);
        $productRepository->method('getList')->willReturn($this->makeSearchResults([$product]));

        $dispatcher = $this->createMock(CampaignDispatcher::class);
        $dispatcher->method('hasCampaignsForTrigger')->willReturn(true);
        $dispatcher->expects(self::never())->method('dispatch');

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')->with(self::stringContains('0 price drop triggers'));

        $this->makeCron($config, $resourceConnection, $productRepository, $dispatcher, $logger)->execute();
    }

    /**
     * Same regression as the customer-path test above, for the guest branch - the two claim
     * sites are separate conditional UPDATEs, each with its own "another process already won
     * this row" outcome.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteDoesNotNotifyGuestWhenAnotherProcessAlreadyClaimedTheRow(): void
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
                'last_known_price' => '100.0000',
            ],
        ]);
        $connection->expects(self::once())->method('update')->willReturn(0);

        $resourceConnection = $this->createMock(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $product = $this->createStub(Product::class);
        $product->method('getId')->willReturn(10);
        $this->currentPrice = 80.0;
        $productRepository = $this->createStub(ProductRepositoryInterface::class);
        $productRepository->method('getList')->willReturn($this->makeSearchResults([$product]));

        $guestNotifier = $this->createMock(GuestPriceWatchNotifier::class);
        $guestNotifier->expects(self::never())->method('notify');

        $this->makeCron(
            $config,
            $resourceConnection,
            $productRepository,
            $this->createStub(CampaignDispatcher::class),
            guestNotifier: $guestNotifier
        )->execute();
    }

    /**
     * Regression: a fixed 'entity_id ASC' order rescanned the same first batch every tick and
     * never reached watches beyond it - the scan must rotate on last_scanned_at (NULLs first).
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteOrdersScanByRotatingCursor(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isPriceWatchEnabled')->willReturn(true);
        $config->method('getPriceWatchScanBatchSize')->willReturn(200);

        $select = $this->createMock(Select::class);
        $select->expects(self::once())->method('from')->with(
            'ordo_price_watch_subscription',
            ['entity_id', 'customer_id', 'guest_email', 'store_id', 'product_id', 'last_known_price']
        )->willReturnSelf();
        $select->method('where')->willReturnSelf();
        $select->expects(self::once())->method('order')
            ->with(['last_scanned_at ASC', 'product_id ASC'])->willReturnSelf();
        $select->method('limit')->willReturnSelf();

        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->method('fetchAll')->willReturn([]);

        $resourceConnection = $this->createMock(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $this->makeCron($config, $resourceConnection)->execute();
    }

    /**
     * Regression: an unchanged row used to have its identical snapshot rewritten on every tick -
     * now only the cursor is stamped, and the snapshot column is left out of the UPDATE.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteStampsCursorWithoutRewritingUnchangedSnapshot(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isPriceWatchEnabled')->willReturn(true);
        $config->method('getPriceWatchScanBatchSize')->willReturn(200);

        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->method('fetchAll')->willReturn([
            ['entity_id' => 1, 'customer_id' => 5, 'product_id' => 10, 'last_known_price' => '100.0000'],
        ]);
        $connection->expects(self::once())->method('update')
            ->with(self::anything(), self::callback(
                static fn (array $data): bool => array_keys($data) === ['last_scanned_at']
            ), self::anything());

        $resourceConnection = $this->createMock(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        // Same price as the snapshot ('100.0000' as the raw DB value) - no change to record.
        $product = $this->createStub(Product::class);
        $product->method('getId')->willReturn(10);
        $this->currentPrice = 100.0;
        $productRepository = $this->createStub(ProductRepositoryInterface::class);
        $productRepository->method('getList')->willReturn($this->makeSearchResults([$product]));

        $dispatcher = $this->createMock(CampaignDispatcher::class);
        $dispatcher->method('hasCampaignsForTrigger')->willReturn(true);
        $dispatcher->expects(self::never())->method('dispatch');

        $this->makeCron($config, $resourceConnection, $productRepository, $dispatcher)->execute();
    }

    /**
     * Regression: watch rows are per customer+product, so a batch can watch the same product
     * many times over - the product must be loaded once per distinct id, not once per row.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteLoadsEachDistinctProductOnlyOnceAcrossMultipleRows(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isPriceWatchEnabled')->willReturn(true);
        $config->method('getPriceWatchScanBatchSize')->willReturn(200);

        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->method('fetchAll')->willReturn([
            ['entity_id' => 1, 'customer_id' => 5, 'product_id' => 10, 'last_known_price' => '100.0000'],
            ['entity_id' => 2, 'customer_id' => 6, 'product_id' => 10, 'last_known_price' => '100.0000'],
        ]);
        $connection->method('update')->willReturn(1);

        $resourceConnection = $this->createMock(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $product = $this->createStub(Product::class);
        $product->method('getId')->willReturn(10);
        $this->currentPrice = 80.0;

        $searchCriteriaBuilder = $this->createMock(SearchCriteriaBuilder::class);
        $searchCriteriaBuilder->expects(self::once())->method('addFilter')
            ->with('entity_id', [10], 'in')->willReturnSelf();
        $searchCriteriaBuilder->method('create')->willReturn($this->createStub(SearchCriteria::class));

        $productRepository = $this->createMock(ProductRepositoryInterface::class);
        $productRepository->expects(self::once())->method('getList')
            ->willReturn($this->makeSearchResults([$product]));

        $dispatcher = $this->createMock(CampaignDispatcher::class);
        $dispatcher->method('hasCampaignsForTrigger')->willReturn(true);
        $dispatcher->expects(self::exactly(2))->method('dispatch');

        $this->makeCron(
            $config,
            $resourceConnection,
            $productRepository,
            $dispatcher,
            searchCriteriaBuilder: $searchCriteriaBuilder
        )->execute();
    }

    /**
     * Two full batches, then one whose second row this run has already read: the rotation has
     * come full circle, so the run ends without checking that row twice. Unchanged rows of a batch
     * are stamped in one query.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteWorksThroughEveryWatchBatchByBatch(): void
    {
        $row = static fn (int $id): array => [
            'entity_id' => $id,
            'customer_id' => $id,
            'product_id' => 10,
            'last_known_price' => '80.0000',
        ];
        [$stamped, $fetches] = $this->scanInBatches([
            [$row(1), $row(2)],
            [$row(3), $row(4)],
            [$row(5), $row(1)],
        ]);

        self::assertSame([[1, 2], [3, 4], [5]], $stamped);
        self::assertSame(3, $fetches);
    }

    /**
     * Out of time inside the second batch: the row already checked is stamped, the other one
     * keeps its place at the front of the rotation, and no further batch is read.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteStopsWhenTheRunIsOutOfTime(): void
    {
        $row = static fn (int $id): array => [
            'entity_id' => $id,
            'customer_id' => $id,
            'product_id' => 10,
            'last_known_price' => '80.0000',
        ];
        $budget = $this->createMock(RunTimeBudget::class);
        $budget->expects(self::once())->method('deadline')->with(240)->willReturn(1000);
        // Three rows and the end of the first batch, one row of the second, then stop: the third
        // row of that batch is not even considered.
        $budget->expects(self::exactly(7))->method('isPast')->with(1000)
            ->willReturnOnConsecutiveCalls(false, false, false, false, false, true, true);

        [$stamped, $fetches] = $this->scanInBatches(
            [[$row(1), $row(2), $row(3)], [$row(4), $row(5), $row(6)], [$row(7)]],
            $budget
        );

        self::assertSame([[1, 2, 3], [4]], $stamped);
        self::assertSame(2, $fetches);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteCountsTheTriggersOfEveryBatch(): void
    {
        $row = static fn (int $id): array => [
            'entity_id' => $id,
            'customer_id' => $id,
            'product_id' => 10,
            'last_known_price' => '100.0000',
        ];
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')->with(self::stringContains('dispatched 3 price drop triggers'));

        $this->scanInBatches([[$row(1), $row(2)], [$row(3)]], logger: $logger);
    }

    /**
     * @param list<list<array<string, mixed>>> $batches what each read of the table returns
     * @return array{list<int[]>, int} ids stamped by each UPDATE, and how many batches were read
     */
    private function scanInBatches(
        array $batches,
        ?RunTimeBudget $budget = null,
        ?LoggerInterface $logger = null
    ): array
    {
        $config = $this->createStub(Config::class);
        $config->method('isPriceWatchEnabled')->willReturn(true);
        $config->method('getPriceWatchScanBatchSize')->willReturn(count($batches[0]));

        $fetches = 0;
        $stamped = [];
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->method('fetchAll')->willReturnCallback(
            static function () use ($batches, &$fetches): array {
                return $batches[$fetches++];
            }
        );
        $connection->method('update')->willReturnCallback(
            static function (string $table, array $data, mixed $where) use (&$stamped): int {
                if (isset($data['notified_at'])) {
                    return 1;
                }
                self::assertSame(['last_scanned_at'], array_keys($data));
                $stamped[] = $where['entity_id IN (?)'];

                return 1;
            }
        );

        $resourceConnection = $this->createMock(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $product = $this->createStub(Product::class);
        $product->method('getId')->willReturn(10);
        $this->currentPrice = 80.0;
        $productRepository = $this->createStub(ProductRepositoryInterface::class);
        $productRepository->method('getList')->willReturn($this->makeSearchResults([$product]));

        $this->makeCron(
            $config,
            $resourceConnection,
            $productRepository,
            logger: $logger,
            runTimeBudget: $budget
        )->execute();

        return [$stamped, $fetches];
    }
}
