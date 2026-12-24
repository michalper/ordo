<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Exception\LocalizedException;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\CouponGenerator;
use Ordo\Automation\Model\Cron\CustomerStoreFilter;
use Ordo\Automation\Model\LoyaltyPointsManager;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class LoyaltyPointsManagerTest extends TestCase
{
    private AdapterInterface $connection;
    private ResourceConnection $resourceConnection;
    private Config $config;
    private CouponGenerator $couponGenerator;
    private LoggerInterface $logger;

    protected function setUp(): void
    {
        $this->connection = $this->createMock(AdapterInterface::class);
        $select = $this->createStub(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('where')->willReturnSelf();
        $select->method('order')->willReturnSelf();
        $this->connection->method('select')->willReturn($select);

        $this->resourceConnection = $this->createStub(ResourceConnection::class);
        $this->resourceConnection->method('getConnection')->willReturn($this->connection);
        $this->resourceConnection->method('getTableName')->willReturnArgument(0);

        $this->config = $this->createStub(Config::class);
        $this->couponGenerator = $this->createMock(CouponGenerator::class);
        $this->logger = $this->createMock(LoggerInterface::class);
    }

    private function makeManager(): LoyaltyPointsManager
    {
        return new LoyaltyPointsManager(
            $this->resourceConnection,
            $this->config,
            $this->couponGenerator,
            $this->logger,
            $this->createStub(CustomerStoreFilter::class)
        );
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetBalanceSumsThePointsDelta(): void
    {
        $this->connection->method('fetchOne')->willReturn('750');

        self::assertSame(750, $this->makeManager()->getBalance(42));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetBalanceReturnsZeroWhenTheCustomerHasNoRows(): void
    {
        $this->connection->method('fetchOne')->willReturn(false);

        self::assertSame(0, $this->makeManager()->getBalance(42));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetHistoryReadsTheCustomersNewestRowsWithTheirOrderNumber(): void
    {
        $select = $this->createMock(Select::class);
        $select->expects(self::once())->method('from')->with(
            ['ledger' => 'ordo_loyalty_points_ledger'],
            ['type', 'points_delta', 'created_at', 'coupon_code']
        )->willReturnSelf();
        $select->expects(self::once())->method('joinLeft')->with(
            ['sales_order' => 'sales_order'],
            'sales_order.entity_id = ledger.order_id',
            ['order_increment_id' => 'increment_id']
        )->willReturnSelf();
        $select->expects(self::once())->method('where')->with('ledger.customer_id = ?', 240)->willReturnSelf();
        $select->expects(self::once())->method('order')
            ->with(['ledger.created_at DESC', 'ledger.entity_id DESC'])->willReturnSelf();
        $select->expects(self::once())->method('limit')->with(50)->willReturnSelf();

        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->expects(self::once())->method('fetchAll')->with($select)->willReturn([
            ['type' => 'redeem', 'points_delta' => '-100', 'created_at' => '2026-12-18 13:00:00',
                'coupon_code' => 'LOYALTY-ABC', 'order_increment_id' => null],
            ['type' => 'earn', 'points_delta' => '120', 'created_at' => '2026-12-10 10:00:00',
                'coupon_code' => null, 'order_increment_id' => '000000045'],
            'not a row',
        ]);
        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnArgument(0);

        $manager = new LoyaltyPointsManager(
            $resourceConnection,
            $this->config,
            $this->couponGenerator,
            $this->logger,
            $this->createStub(CustomerStoreFilter::class)
        );

        self::assertSame(
            [
                ['type' => 'redeem', 'points_delta' => -100, 'created_at' => '2026-12-18 13:00:00',
                    'order_increment_id' => null, 'coupon_code' => 'LOYALTY-ABC'],
                ['type' => 'earn', 'points_delta' => 120, 'created_at' => '2026-12-10 10:00:00',
                    'order_increment_id' => '000000045', 'coupon_code' => null],
            ],
            $manager->getHistory(240, 50)
        );
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testEarnForOrderUsesTheSettingsOfTheGivenStore(): void
    {
        $this->config->method('isLoyaltyPointsEnabled')->willReturnMap([[7, true], [null, false]]);
        $this->config->method('getLoyaltyPointsPerDollar')->willReturnMap([[7, 3], [null, 1]]);
        $this->connection->method('fetchOne')->willReturnOnConsecutiveCalls('1', false);
        $this->connection->expects(self::once())->method('insert')->with(
            'ordo_loyalty_points_ledger',
            self::callback(static fn (array $row): bool => $row['points_delta'] === 30)
        );

        $this->makeManager()->earnForOrder(42, 100, 10.0, 7);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testEarnForOrderDoesNothingWhenDisabled(): void
    {
        $this->config->method('isLoyaltyPointsEnabled')->willReturn(false);

        $this->connection->expects(self::never())->method('insert');

        $this->makeManager()->earnForOrder(42, 100, 99.95);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testEarnForOrderDoesNothingWhenAlreadyEarnedForThisOrder(): void
    {
        $this->config->method('isLoyaltyPointsEnabled')->willReturn(true);
        // GET_LOCK() -> 1 (acquired), hasEarnedForOrder()'s COUNT(*) -> 1 (already earned)
        $this->connection->method('fetchOne')->willReturnOnConsecutiveCalls('1', '1');

        $this->connection->expects(self::never())->method('insert');

        $this->makeManager()->earnForOrder(42, 100, 99.95);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testEarnForOrderDoesNothingWhenTheComputedPointsAreZero(): void
    {
        $this->config->method('isLoyaltyPointsEnabled')->willReturn(true);
        $this->config->method('getLoyaltyPointsPerDollar')->willReturn(1);
        // GET_LOCK() -> 1 (acquired), hasEarnedForOrder()'s COUNT(*) -> 0 (not yet earned)
        $this->connection->method('fetchOne')->willReturnOnConsecutiveCalls('1', '0');

        $this->connection->expects(self::never())->method('insert');

        $this->makeManager()->earnForOrder(42, 100, 0.40);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testEarnForOrderInsertsAnEarnRowForTheComputedPoints(): void
    {
        $this->config->method('isLoyaltyPointsEnabled')->willReturn(true);
        $this->config->method('getLoyaltyPointsPerDollar')->willReturn(2);
        // GET_LOCK() -> 1 (acquired), hasEarnedForOrder()'s COUNT(*) -> 0 (not yet earned)
        $this->connection->method('fetchOne')->willReturnOnConsecutiveCalls('1', '0');

        $this->connection->expects(self::once())->method('insert')
            ->with('ordo_loyalty_points_ledger', self::callback(static function (array $row): bool {
                return $row['customer_id'] === 42
                    && $row['type'] === LoyaltyPointsManager::TYPE_EARN
                    && $row['points_delta'] === 199
                    && $row['order_id'] === 100;
            }));

        $this->makeManager()->earnForOrder(42, 100, 99.95);
    }

    /**
     * Regression: two overlapping saves of the same order (a retried place-order call, or an
     * admin edit racing a webhook resave) could both pass hasEarnedForOrder() before either
     * finished insertRow(), crediting the customer twice for one order - a MySQL named lock,
     * scoped per order, now serializes the whole check+insert sequence. Fails closed (never
     * credit) when the lock itself can't be acquired, the same contract redeem() already has for
     * its own lock.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testEarnForOrderDoesNothingWhenTheEarnLockCannotBeAcquired(): void
    {
        $this->config->method('isLoyaltyPointsEnabled')->willReturn(true);
        $this->connection->method('fetchOne')->willReturn('0'); // GET_LOCK() -> 0 (not acquired)

        $this->connection->expects(self::never())->method('insert');

        $this->makeManager()->earnForOrder(42, 100, 99.95);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testRedeemThrowsWhenDisabled(): void
    {
        $this->config->method('isLoyaltyPointsEnabled')->willReturn(false);

        $this->expectException(LocalizedException::class);

        $this->makeManager()->redeem(42);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testRedeemThrowsWhenNotConfigured(): void
    {
        $this->config->method('isLoyaltyPointsEnabled')->willReturn(true);
        $this->config->method('getLoyaltyPointsRedemptionCost')->willReturn(500);
        $this->config->method('getLoyaltyPointsRedemptionRuleId')->willReturn(0);

        $this->expectException(LocalizedException::class);

        $this->makeManager()->redeem(42);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testRedeemThrowsWhenBalanceIsBelowTheCost(): void
    {
        $this->config->method('isLoyaltyPointsEnabled')->willReturn(true);
        $this->config->method('getLoyaltyPointsRedemptionCost')->willReturn(500);
        $this->config->method('getLoyaltyPointsRedemptionRuleId')->willReturn(7);
        $this->connection->method('fetchOne')->willReturn('100');

        $this->couponGenerator->expects(self::never())->method('generate');
        $this->expectException(LocalizedException::class);

        $this->makeManager()->redeem(42);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testRedeemThrowsWhenTheRedemptionLockCannotBeAcquired(): void
    {
        $this->config->method('isLoyaltyPointsEnabled')->willReturn(true);
        $this->config->method('getLoyaltyPointsRedemptionCost')->willReturn(500);
        $this->config->method('getLoyaltyPointsRedemptionRuleId')->willReturn(7);
        // GET_LOCK() -> 0 (not acquired); the lock is the per-customer one expiry shares.
        $this->connection->expects(self::once())->method('fetchOne')
            ->with('SELECT GET_LOCK(?, 5)', ['ordo_loyalty_redeem_customer_42'])
            ->willReturn('0');

        $this->couponGenerator->expects(self::never())->method('generate');
        $this->connection->expects(self::never())->method('insert');
        $this->expectException(LocalizedException::class);

        $this->makeManager()->redeem(42);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testRedeemGeneratesACouponAndInsertsARedeemRow(): void
    {
        $this->config->method('isLoyaltyPointsEnabled')->willReturn(true);
        $this->config->method('getLoyaltyPointsRedemptionCost')->willReturn(500);
        $this->config->method('getLoyaltyPointsRedemptionRuleId')->willReturn(7);
        $this->connection->method('fetchOne')->willReturn('600');
        $this->couponGenerator->expects(self::once())->method('generate')->with(7, 'LOYALTY')
            ->willReturn('LOYALTY-ABC123');

        $this->connection->expects(self::once())->method('insert')
            ->with('ordo_loyalty_points_ledger', self::callback(static function (array $row): bool {
                return $row['customer_id'] === 42
                    && $row['type'] === LoyaltyPointsManager::TYPE_REDEEM
                    && $row['points_delta'] === -500
                    && $row['coupon_code'] === 'LOYALTY-ABC123';
            }));

        self::assertSame('LOYALTY-ABC123', $this->makeManager()->redeem(42));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testAwardBonusDoesNothingWhenDisabled(): void
    {
        $this->config->method('isLoyaltyPointsEnabled')->willReturn(false);

        $this->connection->expects(self::never())->method('insert');

        $this->makeManager()->awardBonus(42, 100, 'Signup bonus.');
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testAwardBonusDoesNothingWhenPointsIsZeroOrNegative(): void
    {
        $this->config->method('isLoyaltyPointsEnabled')->willReturn(true);

        $this->connection->expects(self::never())->method('insert');

        $this->makeManager()->awardBonus(42, 0, 'Signup bonus.');
        $this->makeManager()->awardBonus(42, -5, 'Signup bonus.');
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testAwardBonusInsertsAnEarnRowWithNoOrderId(): void
    {
        $this->config->method('isLoyaltyPointsEnabled')->willReturn(true);

        $this->connection->expects(self::once())->method('insert')
            ->with('ordo_loyalty_points_ledger', self::callback(static function (array $row): bool {
                return $row['customer_id'] === 42
                    && $row['type'] === LoyaltyPointsManager::TYPE_EARN
                    && $row['points_delta'] === 100
                    && $row['order_id'] === null
                    && $row['coupon_code'] === null;
            }));

        $this->makeManager()->awardBonus(42, 100, 'Signup bonus.');
    }
}
