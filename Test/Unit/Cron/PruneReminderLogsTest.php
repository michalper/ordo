<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Cron;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use Ordo\Automation\Cron\PruneReminderLogs;
use Ordo\Automation\Helper\Config;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

#[AllowMockObjectsWithoutExpectations]
class PruneReminderLogsTest extends TestCase
{
    use MakesCronRunLoggerTrait;
    use MakesBatchedRowDeleterTrait;

    private const string STALLED_PAYMENT_GUARD = 'NOT EXISTS (SELECT 1 FROM `sales_order` AS o'
        . ' WHERE o.entity_id = `ordo_stalled_payment_reminder_log`.order_id AND o.state = \'pending_payment\')';
    private const string REORDER_GUARD = 'NOT EXISTS (SELECT 1 FROM `ordo_reorder_cycle` AS c'
        . ' WHERE c.entity_id = `ordo_reorder_reminder_log`.reorder_cycle_id'
        . ' AND `ordo_reorder_reminder_log`.sent_at >= DATE_ADD(c.last_order_date, INTERVAL 1 DAY))';

    /**
     * Per-setting values: [default scope, store 1, store 2].
     *
     * @var array<string, array{int, int, int}>
     */
    private array $settings = [
        'quoteLifetime' => [30, 30, 30],
        'tracking' => [7, 7, 7],
        'wishlistDelay' => [7, 7, 7],
        'wishlistMaxAge' => [30, 30, 30],
        'cooldown' => [7, 7, 7],
        'warning' => [14, 14, 14],
    ];

    public function testDefaultsPruneEveryLogAtTheRetentionAndLogPerTable(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')->with(
            'Ordo_Automation: pruned reminder history older than 90 days (ordo_reorder_reminder_log 1,'
            . ' ordo_offer_reminder_log 2, ordo_checkout_abandoned_reminder_log 3,'
            . ' ordo_abandoned_cart_reminder_log 9, ordo_browse_abandoned_reminder_log 4,'
            . ' ordo_wishlist_abandoned_reminder_log 5, ordo_credit_limit_alert_log 6,'
            . ' ordo_loyalty_points_expiring_reminder_log 7, ordo_stalled_payment_reminder_log 8).'
        );

        $this->makeCron(90, [1, 2, 3, 9, 4, 5, 6, 7, 8], $logger)->execute();

        $expected = [
            ['ordo_reorder_reminder_log', 'sent_at'],
            ['ordo_offer_reminder_log', 'sent_at'],
            ['ordo_checkout_abandoned_reminder_log', 'sent_at'],
            ['ordo_abandoned_cart_reminder_log', 'sent_at'],
            ['ordo_browse_abandoned_reminder_log', 'sent_at'],
            ['ordo_wishlist_abandoned_reminder_log', 'sent_at'],
            ['ordo_credit_limit_alert_log', 'sent_at'],
            ['ordo_loyalty_points_expiring_reminder_log', 'dispatched_at'],
            ['ordo_stalled_payment_reminder_log', 'sent_at'],
        ];
        self::assertCount(9, $this->deleteCalls);
        foreach ($expected as $i => [$table, $column]) {
            [$calledTable, $where, $deadline] = $this->deleteCalls[$i];
            self::assertSame($table, $calledTable);
            self::assertSame(1234, $deadline);
            self::assertDateNear(strtotime('-90 days'), $where[$column . ' < ?']);
            $extra = match ($table) {
                'ordo_stalled_payment_reminder_log' => [0 => self::STALLED_PAYMENT_GUARD],
                'ordo_reorder_reminder_log' => [0 => self::REORDER_GUARD],
                default => [],
            };
            self::assertSame([$column . ' < ?' => $where[$column . ' < ?']] + $extra, $where);
        }
    }

    public function testKeepsEachLogAsLongAsItsFeatureStillReadsItTakingTheLongestStore(): void
    {
        $this->settings = [
            'quoteLifetime' => [30, 120, 30],
            'tracking' => [7, 7, 200],
            'wishlistDelay' => [10, 7, 7],
            'wishlistMaxAge' => [100, 30, 30],
            'cooldown' => [7, 95, 7],
            'warning' => [14, 14, 89],
        ];

        $this->makeCron(90, [0, 0, 0, 0, 0, 0, 0, 0, 0], $this->createStub(LoggerInterface::class))->execute();

        $days = [];
        foreach ($this->deleteCalls as [$table, $where]) {
            $timestamp = strtotime((string) reset($where));
            $days[$table] = (int) round((time() - (int) $timestamp) / 86400);
        }
        self::assertSame([
            'ordo_reorder_reminder_log' => 90,
            'ordo_offer_reminder_log' => 90,
            'ordo_checkout_abandoned_reminder_log' => 121,
            'ordo_abandoned_cart_reminder_log' => 121,
            'ordo_browse_abandoned_reminder_log' => 201,
            'ordo_wishlist_abandoned_reminder_log' => 111,
            'ordo_credit_limit_alert_log' => 96,
            'ordo_loyalty_points_expiring_reminder_log' => 90,
            'ordo_stalled_payment_reminder_log' => 90,
        ], $days);
    }

    public function testSkipsTheWishlistLogWhileAnyStoreHasNoMaxAge(): void
    {
        $this->settings['wishlistMaxAge'] = [30, 30, 0];

        $this->makeCron(30, [0, 0, 0, 0, 0, 0, 0, 0], $this->createStub(LoggerInterface::class))->execute();

        self::assertNotContains('ordo_wishlist_abandoned_reminder_log', array_column($this->deleteCalls, 0));
        // A short retention still yields to the longest feature window plus one day.
        self::assertDateNear(strtotime('-31 days'), $this->deleteCalls[2][1]['sent_at < ?']);
    }

    public function testReorderLogFollowsTheRetentionDownToOneDayAndReliesOnItsGuardInstead(): void
    {
        // The reorder log needs no age floor of its own: its guard keeps every row that still
        // stops a repeat, so even a one-day retention prunes it at one day.
        $this->makeCron(1, [0, 0, 0, 0, 0, 0, 0, 0, 0], $this->createStub(LoggerInterface::class))->execute();

        [$table, $where] = $this->deleteCalls[0];
        self::assertSame('ordo_reorder_reminder_log', $table);
        self::assertDateNear(strtotime('-1 day'), $where['sent_at < ?']);
        self::assertSame(self::REORDER_GUARD, $where[0]);
    }

    /**
     * @param list<int> $deleted
     */
    private function makeCron(int $retentionDays, array $deleted, LoggerInterface $logger): PruneReminderLogs
    {
        $pick = fn (string $setting): \Closure => fn (?int $storeId): int => $this->settings[$setting][$storeId ?? 0];

        $config = $this->createStub(Config::class);
        $config->method('getReminderLogRetentionDays')->willReturn($retentionDays);
        $config->method('getTrackingRetentionDays')->willReturnCallback($pick('tracking'));
        $config->method('getWishlistAbandonmentDelayDays')->willReturnCallback($pick('wishlistDelay'));
        $config->method('getWishlistAbandonmentMaxAgeDays')->willReturnCallback($pick('wishlistMaxAge'));
        $config->method('getCreditLimitAlertCooldownDays')->willReturnCallback($pick('cooldown'));
        $config->method('getLoyaltyPointsExpiryWarningDays')->willReturnCallback($pick('warning'));

        $scopeConfig = $this->createStub(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')->willReturnCallback(
            fn (string $path, string $scope, ?int $storeId): string => $path === 'checkout/cart/delete_quote_after'
                && $scope === 'store' ? (string) $this->settings['quoteLifetime'][$storeId ?? 0] : '999'
        );

        $stores = [];
        foreach ([1, 2] as $id) {
            $store = $this->createStub(StoreInterface::class);
            $store->method('getId')->willReturn((string) $id);
            $stores[] = $store;
        }
        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getStores')->willReturn($stores);

        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('quoteIdentifier')->willReturnCallback(static fn (string $name): string => "`{$name}`");
        $connection->method('quoteInto')->willReturnCallback(
            static fn (string $text, string $value): string => str_replace('?', "'{$value}'", $text)
        );
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnArgument(0);

        return new PruneReminderLogs(
            $config,
            $scopeConfig,
            $storeManager,
            $resource,
            $this->makeBatchedRowDeleter($deleted),
            $this->makeCronRunLogger($logger)
        );
    }
}
