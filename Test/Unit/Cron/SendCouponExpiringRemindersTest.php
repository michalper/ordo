<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Cron;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Ordo\Automation\Api\Data\CampaignTriggerInterface;
use Ordo\Automation\Cron\SendCouponExpiringReminders;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\CampaignDispatcher;
use Ordo\Automation\Model\Queue\CampaignDispatchPublisher;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

#[AllowMockObjectsWithoutExpectations]
class SendCouponExpiringRemindersTest extends TestCase
{
    use MakesCronRunLoggerTrait;

    private AdapterInterface&MockObject $connection;
    private CampaignDispatchPublisher&MockObject $publisher;
    private LoggerInterface&MockObject $logger;

    /** @var array<int, array{mixed, mixed}> */
    private array $whereCalls = [];

    /** @var array<int, array{mixed, mixed, mixed}> */
    private array $updates = [];

    /** @var array<int, array<int, mixed>> */
    private array $selectParts = [];

    protected function setUp(): void
    {
        $select = $this->createMock(Select::class);
        $select->method('from')->willReturnCallback(function (...$args) use ($select) {
            $this->selectParts[] = array_slice($args, 0, 2);

            return $select;
        });
        $select->method('joinInner')->willReturnCallback(function (...$args) use ($select) {
            $this->selectParts[] = array_slice($args, 0, 3);

            return $select;
        });
        $select->method('where')->willReturnCallback(function ($condition, $value = null) use ($select) {
            $this->whereCalls[] = [$condition, $value];

            return $select;
        });

        $this->connection = $this->createMock(AdapterInterface::class);
        $this->connection->method('select')->willReturn($select);
        $this->publisher = $this->createMock(CampaignDispatchPublisher::class);
        $this->logger = $this->createMock(LoggerInterface::class);
    }

    public function testAnUnusedCouponInsideTheWindowIsRemindedOnceWithItsCodeAndDate(): void
    {
        $this->rows([['coupon_id' => '4', 'customer_id' => '274', 'expires_at' => '2026-12-20 13:00:00', 'code' => 'QAEXP-1']]);
        $this->claims(1);
        $this->publisher->expects(self::once())->method('publishMany')->with(
            CampaignTriggerInterface::TRIGGER_COUPON_EXPIRING,
            self::identicalTo([
                ['customer_id' => 274, 'coupon_code' => 'QAEXP-1', 'coupon_expires_at' => '2026-12-20'],
            ])
        );
        $this->logger->expects(self::once())->method('info')
            ->with('Ordo_Automation: queued 1 coupon expiring triggers.');

        $this->cron(3)->execute();

        self::assertSame([
            [['e' => 'ordo_coupon_expiry'], ['e.coupon_id', 'e.customer_id', 'e.expires_at']],
            [['c' => 'salesrule_coupon'], 'c.coupon_id = e.coupon_id', ['c.code']],
        ], $this->selectParts);

        self::assertSame('ordo_coupon_expiry', $this->updates[0][0]);
        self::assertSame(['coupon_id = ?' => 4, 'reminded_at IS NULL'], $this->updates[0][2]);
        self::assertContains(['e.reminded_at IS NULL', null], $this->whereCalls);
        self::assertContains(['e.customer_id IS NOT NULL', null], $this->whereCalls);
        self::assertContains(['c.times_used = 0', null], $this->whereCalls);
        $lifetime = end($this->whereCalls);
        self::assertStringContainsString('c.created_at < e.expires_at - INTERVAL 3 DAY OR ', $lifetime[0]);
        self::assertEqualsWithDelta(time(), strtotime($lifetime[1] . ' UTC'), 5);
        $this->assertWindow(3);
    }

    /**
     * Another run claimed it between the scan and the claim: nothing is sent twice.
     */
    public function testACouponAnotherRunAlreadyClaimedIsSkipped(): void
    {
        $this->rows([
            ['coupon_id' => '4', 'customer_id' => '274', 'expires_at' => '2026-12-20 13:00:00', 'code' => 'TAKEN'],
            ['coupon_id' => '5', 'customer_id' => '275', 'expires_at' => '2026-12-20 13:00:00', 'code' => 'FREE'],
        ]);
        $this->connection->method('update')->willReturnCallback(
            static fn ($table, $bind, $where): int => $where['coupon_id = ?'] === 4 ? 0 : 1
        );
        $this->publisher->expects(self::once())->method('publishMany')->with(
            CampaignTriggerInterface::TRIGGER_COUPON_EXPIRING,
            self::callback(static fn (array $contexts): bool => array_column($contexts, 'coupon_code') === ['FREE'])
        );
        $this->logger->expects(self::once())->method('info')
            ->with('Ordo_Automation: queued 1 coupon expiring triggers.');

        $this->cron(3)->execute();
    }

    public function testNothingIsQueuedWhenAnotherRunClaimedEveryCoupon(): void
    {
        $this->rows([['coupon_id' => '4', 'customer_id' => '274', 'expires_at' => '2026-12-20 13:00:00', 'code' => 'TAKEN']]);
        $this->claims(0);
        $this->publisher->expects(self::never())->method('publishMany');
        $this->logger->expects(self::once())->method('info')
            ->with('Ordo_Automation: queued 0 coupon expiring triggers.');

        $this->cron(3)->execute();
    }

    public function testAFailedPublishReleasesTheClaimsForTheNextRun(): void
    {
        $this->rows([
            ['coupon_id' => '4', 'customer_id' => '274', 'expires_at' => '2026-12-20 13:00:00', 'code' => 'A'],
            ['coupon_id' => '5', 'customer_id' => '275', 'expires_at' => '2026-12-20 13:00:00', 'code' => 'B'],
        ]);
        $this->claims(1);
        $this->publisher->method('publishMany')->willThrowException(new \RuntimeException('queue down'));
        $this->logger->expects(self::once())->method('error')
            ->with(self::stringContains('queue 2 coupon expiring triggers'));
        $this->logger->expects(self::once())->method('info')
            ->with('Ordo_Automation: queued 0 coupon expiring triggers.');

        $this->cron(3)->execute();

        self::assertSame(
            ['ordo_coupon_expiry', ['reminded_at' => null], ['coupon_id IN (?)' => [4, 5]]],
            $this->updates[2]
        );
    }

    public function testCouponsAreClaimedAndQueuedInBatches(): void
    {
        $rows = [];
        for ($id = 1; $id <= 501; $id++) {
            $rows[] = [
                'coupon_id' => (string) $id,
                'customer_id' => '274',
                'expires_at' => '2026-12-20 13:00:00',
                'code' => 'C' . $id,
            ];
        }
        $this->rows($rows);
        $this->claims(1);
        $sizes = [];
        $this->publisher->method('publishMany')->willReturnCallback(
            function (string $trigger, array $contexts) use (&$sizes): void {
                $sizes[] = count($contexts);
            }
        );
        $this->logger->expects(self::once())->method('info')
            ->with('Ordo_Automation: queued 501 coupon expiring triggers.');

        $this->cron(3)->execute();

        self::assertSame([500, 1], $sizes);
    }

    public function testNothingIsReadWhenNoCampaignListens(): void
    {
        $this->connection->expects(self::never())->method('fetchAll');
        $this->publisher->expects(self::never())->method('publishMany');

        $this->cron(3, hasCampaign: false)->execute();
    }

    public function testZeroDaysTurnsTheReminderOff(): void
    {
        $this->connection->expects(self::never())->method('fetchAll');
        $this->publisher->expects(self::never())->method('publishMany');

        $this->cron(0)->execute();
    }

    private function assertWindow(int $days): void
    {
        $values = [];
        foreach ($this->whereCalls as [$condition, $value]) {
            $values[$condition] = (string) $value;
        }
        self::assertStringStartsWith(gmdate('Y-m-d H:i', time()), $values['e.expires_at > ?']);
        self::assertStringStartsWith(gmdate('Y-m-d H:i', time() + $days * 86400), $values['e.expires_at <= ?']);
    }

    /**
     * @param array<int, array<string, string>> $rows
     */
    private function rows(array $rows): void
    {
        $this->connection->method('fetchAll')->willReturn($rows);
    }

    private function claims(int $affected): void
    {
        $this->connection->method('update')->willReturnCallback(function ($table, $bind, $where) use ($affected) {
            $this->updates[] = [$table, $bind, $where];

            return $bind['reminded_at'] === null ? 1 : $affected;
        });
    }

    private function cron(int $daysBefore, bool $hasCampaign = true): SendCouponExpiringReminders
    {
        $config = $this->createStub(Config::class);
        $config->method('getCouponExpiryReminderDaysBefore')->willReturn($daysBefore);

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($this->connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $timezone = $this->createStub(TimezoneInterface::class);
        $timezone->method('date')->willReturnCallback(fn (\DateTimeInterface $date) => $date);
        $timezone->method('formatDate')->willReturnCallback(fn (\DateTimeInterface $date) => $date->format('Y-m-d'));

        $dispatcher = $this->createStub(CampaignDispatcher::class);
        $dispatcher->method('hasCampaignsForTrigger')->willReturnCallback(
            static fn (string $trigger): bool => $hasCampaign
                && $trigger === CampaignTriggerInterface::TRIGGER_COUPON_EXPIRING
        );

        return new SendCouponExpiringReminders(
            $config,
            $resourceConnection,
            $dispatcher,
            $this->makeCronRunLogger($this->logger),
            $timezone,
            $this->publisher
        );
    }
}
