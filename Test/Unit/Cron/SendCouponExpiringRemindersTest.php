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
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

#[AllowMockObjectsWithoutExpectations]
class SendCouponExpiringRemindersTest extends TestCase
{
    use MakesCronRunLoggerTrait;

    private AdapterInterface&MockObject $connection;
    private CampaignDispatcher&MockObject $dispatcher;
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
        $this->dispatcher = $this->createMock(CampaignDispatcher::class);
        $this->logger = $this->createMock(LoggerInterface::class);
    }

    public function testAnUnusedCouponInsideTheWindowIsRemindedOnceWithItsCodeAndDate(): void
    {
        $this->rows([['coupon_id' => '4', 'customer_id' => '274', 'expires_at' => '2026-12-20 13:00:00', 'code' => 'QAEXP-1']]);
        $this->claims(1);
        $this->dispatcher->expects(self::once())->method('dispatch')->with(
            CampaignTriggerInterface::TRIGGER_COUPON_EXPIRING,
            self::identicalTo(['customer_id' => 274, 'coupon_code' => 'QAEXP-1', 'coupon_expires_at' => '2026-12-20'])
        );
        $this->logger->expects(self::once())->method('info')
            ->with('Ordo_Automation: dispatched 1 coupon expiring triggers.');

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
        $this->dispatcher->expects(self::once())->method('dispatch')->with(
            CampaignTriggerInterface::TRIGGER_COUPON_EXPIRING,
            self::callback(static fn (array $context): bool => $context['coupon_code'] === 'FREE')
        );
        $this->logger->expects(self::once())->method('info')
            ->with('Ordo_Automation: dispatched 1 coupon expiring triggers.');

        $this->cron(3)->execute();
    }

    public function testAFailedDispatchReleasesTheClaimForTheNextRun(): void
    {
        $this->rows([
            ['coupon_id' => '4', 'customer_id' => '274', 'expires_at' => '2026-12-20 13:00:00', 'code' => 'A'],
            ['coupon_id' => '5', 'customer_id' => '275', 'expires_at' => '2026-12-20 13:00:00', 'code' => 'B'],
        ]);
        $this->claims(1);
        $this->dispatcher->expects(self::exactly(2))->method('dispatch')->willReturnCallback(
            function (string $trigger, array $context): void {
                if ($context['coupon_code'] === 'A') {
                    throw new \RuntimeException('queue down');
                }
            }
        );
        $this->logger->expects(self::once())->method('error');
        $this->logger->expects(self::once())->method('info')
            ->with('Ordo_Automation: dispatched 1 coupon expiring triggers.');

        $this->cron(3)->execute();

        self::assertContains(['ordo_coupon_expiry', ['reminded_at' => null], ['coupon_id = ?' => 4]], $this->updates);
        self::assertNotContains(['ordo_coupon_expiry', ['reminded_at' => null], ['coupon_id = ?' => 5]], $this->updates);
    }

    public function testZeroDaysTurnsTheReminderOff(): void
    {
        $this->connection->expects(self::never())->method('fetchAll');
        $this->dispatcher->expects(self::never())->method('dispatch');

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

    private function cron(int $daysBefore): SendCouponExpiringReminders
    {
        $config = $this->createStub(Config::class);
        $config->method('getCouponExpiryReminderDaysBefore')->willReturn($daysBefore);

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($this->connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $timezone = $this->createStub(TimezoneInterface::class);
        $timezone->method('date')->willReturnCallback(fn (\DateTimeInterface $date) => $date);
        $timezone->method('formatDate')->willReturnCallback(fn (\DateTimeInterface $date) => $date->format('Y-m-d'));

        return new SendCouponExpiringReminders(
            $config,
            $resourceConnection,
            $this->dispatcher,
            $this->makeCronRunLogger($this->logger),
            $timezone
        );
    }
}
