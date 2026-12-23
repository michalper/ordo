<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Math\Random;
use Magento\Framework\DB\Select;
use Magento\SalesRule\Api\Data\CouponInterface;
use Magento\SalesRule\Model\Coupon;
use Magento\SalesRule\Model\CouponFactory;
use Magento\SalesRule\Model\ResourceModel\Coupon as CouponResource;
use Magento\SalesRule\Model\Rule;
use Ordo\Automation\Model\CouponGenerator;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class CouponGeneratorTest extends TestCase
{
    private ResourceConnection&\PHPUnit\Framework\MockObject\MockObject $resourceConnection;
    private AdapterInterface&\PHPUnit\Framework\MockObject\MockObject $connection;
    private LoggerInterface&\PHPUnit\Framework\MockObject\MockObject $logger;
    private Select&\PHPUnit\Framework\MockObject\MockObject $select;
    private string|false $manualRuleId = false;

    protected function setUp(): void
    {
        $this->resourceConnection = $this->createMock(ResourceConnection::class);
        $this->connection = $this->createMock(AdapterInterface::class);
        $this->resourceConnection->method('getConnection')->willReturn($this->connection);
        $this->resourceConnection->method('getTableName')
            ->willReturnCallback(fn (string $table) => $table);
        $this->select = $this->createMock(Select::class);
        $this->select->method('from')->willReturnSelf();
        $this->select->method('where')->willReturnSelf();
        $this->connection->method('select')->willReturn($this->select);
        // No row: not a "Specific Coupon" rule without "Use Auto Generation".
        $this->manualRuleId = false;
        $this->connection->method('fetchOne')->willReturnCallback(fn () => $this->manualRuleId);
        $this->logger = $this->createMock(LoggerInterface::class);
    }

    private function makeGenerator(CouponFactory $couponFactory, CouponResource $couponResource, Random $random): CouponGenerator
    {
        return new CouponGenerator(
            $couponFactory,
            $couponResource,
            $random,
            $this->resourceConnection,
            $this->logger
        );
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGenerateBuildsAndSavesCoupon(): void
    {
        $couponFactory = $this->createStub(CouponFactory::class);
        $couponResource = $this->createMock(CouponResource::class);
        $random = $this->createMock(Random::class);
        $random->method('getRandomString')->willReturnMap([[10, 'abcdef1234']]);

        $coupon = $this->createMock(Coupon::class);
        $coupon->expects(self::once())->method('setRuleId')->with(7);
        $coupon->expects(self::once())->method('setCode')->with('ORDO-ABCDEF1234');
        $coupon->expects(self::once())->method('setType')
            ->with(CouponInterface::TYPE_GENERATED);
        $coupon->expects(self::once())->method('setUsageLimit')->with(1);
        $coupon->expects(self::once())->method('setUsagePerCustomer')->with(1);
        // Deliberately never called — see CouponGenerator's own comment: leaving is_primary
        // unset keeps the column NULL, which is what the admin's coupon codes grid filters on.
        $coupon->expects(self::never())->method('setIsPrimary');
        $couponFactory->method('create')->willReturn($coupon);

        $couponResource->expects(self::once())->method('save')->with($coupon);
        $this->connection->expects(self::never())->method('insert');

        $generator = $this->makeGenerator($couponFactory, $couponResource, $random);

        self::assertSame('ORDO-ABCDEF1234', $generator->generate(7));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testARuleWithoutAutoGenerationGetsAManualCode(): void
    {
        $couponFactory = $this->createStub(CouponFactory::class);
        $random = $this->createStub(Random::class);
        $random->method('getRandomString')->willReturn('abc');
        $coupon = $this->createMock(Coupon::class);
        $couponFactory->method('create')->willReturn($coupon);

        $this->manualRuleId = '7';
        $conditions = [];
        $this->select->expects(self::once())->method('from')->with('salesrule', ['rule_id'])->willReturnSelf();
        $this->select->method('where')->willReturnCallback(function (string $condition, mixed $value) use (&$conditions) {
            $conditions[$condition] = $value;

            return $this->select;
        });
        $coupon->expects(self::once())->method('setType')->with(CouponInterface::TYPE_MANUAL);

        $this->makeGenerator($couponFactory, $this->createStub(CouponResource::class), $random)->generate(7);

        self::assertSame(
            ['rule_id = ?' => 7, 'coupon_type = ?' => Rule::COUPON_TYPE_SPECIFIC, 'use_auto_generation = ?' => 0],
            $conditions
        );
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGenerateUsesCustomPrefixAndUsageLimit(): void
    {
        $couponFactory = $this->createStub(CouponFactory::class);
        $couponResource = $this->createStub(CouponResource::class);
        $random = $this->createMock(Random::class);
        $random->method('getRandomString')->willReturn('xyz');

        $coupon = $this->createMock(Coupon::class);
        $coupon->expects(self::once())->method('setCode')->with('WELCOME-XYZ');
        $coupon->expects(self::once())->method('setUsageLimit')->with(5);
        $couponFactory->method('create')->willReturn($coupon);

        $generator = $this->makeGenerator($couponFactory, $couponResource, $random);

        self::assertSame('WELCOME-XYZ', $generator->generate(1, 'WELCOME', 5));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGenerateLogsCampaignAttributionWhenCampaignIdGiven(): void
    {
        $couponFactory = $this->createStub(CouponFactory::class);
        $couponResource = $this->createStub(CouponResource::class);
        $random = $this->createStub(Random::class);
        $random->method('getRandomString')->willReturn('abc');

        $coupon = $this->createStub(Coupon::class);
        $coupon->method('getId')->willReturn(99);
        $couponFactory->method('create')->willReturn($coupon);

        $this->connection->expects(self::once())->method('insert')->with(
            'ordo_coupon_campaign_log',
            ['coupon_id' => 99, 'campaign_id' => 42]
        );

        $generator = $this->makeGenerator($couponFactory, $couponResource, $random);

        $generator->generate(1, campaignId: 42);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGenerateDoesNotLogAttributionWhenNoCampaignIdGiven(): void
    {
        $couponFactory = $this->createStub(CouponFactory::class);
        $couponResource = $this->createStub(CouponResource::class);
        $random = $this->createStub(Random::class);
        $random->method('getRandomString')->willReturn('abc');
        $couponFactory->method('create')->willReturn($this->createStub(Coupon::class));

        $this->connection->expects(self::never())->method('insert');

        $generator = $this->makeGenerator($couponFactory, $couponResource, $random);

        $generator->generate(1);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGenerateStillReturnsCodeWhenAttributionLoggingThrows(): void
    {
        $couponFactory = $this->createStub(CouponFactory::class);
        $couponResource = $this->createStub(CouponResource::class);
        $random = $this->createStub(Random::class);
        $random->method('getRandomString')->willReturn('abc');

        $coupon = $this->createStub(Coupon::class);
        $coupon->method('getId')->willReturn(99);
        $couponFactory->method('create')->willReturn($coupon);

        $this->connection->method('insert')->willThrowException(new \RuntimeException('DB down'));
        $this->logger->expects(self::once())->method('error');

        $generator = $this->makeGenerator($couponFactory, $couponResource, $random);

        self::assertSame('ORDO-ABC', $generator->generate(1, campaignId: 42));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testValidDaysDatesTheCouponAndRecordsItsExpiryForTheCustomer(): void
    {
        $couponFactory = $this->createStub(CouponFactory::class);
        $random = $this->createStub(Random::class);
        $random->method('getRandomString')->willReturn('abc');
        $coupon = $this->createMock(Coupon::class);
        $coupon->method('getId')->willReturn(99);
        $couponFactory->method('create')->willReturn($coupon);

        $expected = gmdate('Y-m-d H:i', time() + 7 * 86400);
        $coupon->expects(self::once())->method('setExpirationDate')->with(
            self::callback(fn (string $date) => str_starts_with($date, $expected))
        );
        $inserts = [];
        $this->connection->method('insert')->willReturnCallback(function (string $table, array $row) use (&$inserts) {
            $inserts[$table] = $row;

            return 1;
        });

        $this->makeGenerator($couponFactory, $this->createStub(CouponResource::class), $random)
            ->generate(1, campaignId: 42, validDays: 7, customerId: 274);

        self::assertSame(99, $inserts['ordo_coupon_expiry']['coupon_id']);
        self::assertSame(274, $inserts['ordo_coupon_expiry']['customer_id']);
        self::assertStringStartsWith($expected, $inserts['ordo_coupon_expiry']['expires_at']);
        self::assertSame(['coupon_id' => 99, 'campaign_id' => 42], $inserts['ordo_coupon_campaign_log']);
    }

    /**
     * A coupon from a campaign that ran without a customer still expires; it just can't be
     * reminded about.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testAnExpiryWithoutACustomerIsStillRecorded(): void
    {
        $couponFactory = $this->createStub(CouponFactory::class);
        $random = $this->createStub(Random::class);
        $random->method('getRandomString')->willReturn('abc');
        $coupon = $this->createStub(Coupon::class);
        $coupon->method('getId')->willReturn(99);
        $couponFactory->method('create')->willReturn($coupon);

        $this->connection->expects(self::once())->method('insert')->with(
            'ordo_coupon_expiry',
            self::callback(fn (array $row) => $row['customer_id'] === null)
        );

        $this->makeGenerator($couponFactory, $this->createStub(CouponResource::class), $random)
            ->generate(1, validDays: 3, customerId: 0);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testNoValidDaysMeansNoExpiry(): void
    {
        $couponFactory = $this->createStub(CouponFactory::class);
        $random = $this->createStub(Random::class);
        $random->method('getRandomString')->willReturn('abc');
        $coupon = $this->createMock(Coupon::class);
        $couponFactory->method('create')->willReturn($coupon);

        $coupon->expects(self::never())->method('setExpirationDate');
        $this->connection->expects(self::never())->method('insert');

        $this->makeGenerator($couponFactory, $this->createStub(CouponResource::class), $random)
            ->generate(1, validDays: 0, customerId: 274);
    }
}
