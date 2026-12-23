<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\CouponGenerator;
use Ordo\Automation\Model\Cron\CustomerStoreFilter;
use Ordo\Automation\Model\LoyaltyPointsManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * LoyaltyPointsManager::expireOldEarnedPoints() against a small in-memory ledger: the adapter
 * stub evaluates exactly the conditions the code builds (an unexpected condition fails the
 * test), so each scenario checks the resulting ledger rather than individual calls.
 */
class LoyaltyPointsExpiryTest extends TestCase
{
    /** @var array<int, array{entity_id: int, customer_id: int, type: string, points_delta: int, created_at: string, expired_at: ?string}> */
    private array $ledger = [];

    /** @var array<int, \stdClass> select object id => what was built on it */
    private array $selects = [];

    /** @var list<string> */
    private array $events = [];

    /** @var int[] customers whose lock is busy */
    private array $lockedCustomers = [];

    /** @var int[] customers whose expire insert fails */
    private array $failingCustomers = [];

    /** @var list<array{string, string}> */
    private array $logs = [];

    /** @var array<int, array<string, mixed>> ledger as it was when the transaction began */
    private array $snapshot = [];

    private function daysAgo(int $days): string
    {
        return date('Y-m-d H:i:s', time() - $days * 86400);
    }

    private function addRow(int $customerId, string $type, int $points, int $daysAgo, ?string $expiredAt = null): void
    {
        $id = count($this->ledger) + 1;
        $this->ledger[$id] = [
            'entity_id' => $id,
            'customer_id' => $customerId,
            'type' => $type,
            'points_delta' => $points,
            'created_at' => $this->daysAgo($daysAgo),
            'expired_at' => $expiredAt,
        ];
    }

    private function balance(int $customerId): int
    {
        return array_sum(array_column(
            array_filter($this->ledger, static fn (array $row): bool => $row['customer_id'] === $customerId),
            'points_delta'
        ));
    }

    /**
     * @return list<int>
     */
    private function expiredPoints(int $customerId): array
    {
        return array_values(array_map(
            static fn (array $row): int => $row['points_delta'],
            array_filter(
                $this->ledger,
                static fn (array $row): bool => $row['customer_id'] === $customerId && $row['type'] === 'expire'
            )
        ));
    }

    /**
     * @param array<string, mixed> $where
     * @return list<array<string, mixed>>
     */
    private function matching(array $where): array
    {
        $rows = array_filter($this->ledger, static function (array $row) use ($where): bool {
            foreach ($where as $condition => $value) {
                $ok = match ($condition) {
                    'customer_id = ?' => $row['customer_id'] === $value,
                    'customer_id NOT IN (?)' => !in_array($row['customer_id'], $value, true),
                    'type = ?' => $row['type'] === $value,
                    'expired_at IS NULL' => $row['expired_at'] === null,
                    'created_at <= ?' => $row['created_at'] <= $value,
                    'created_at > ?' => $row['created_at'] > $value,
                    default => throw new \LogicException('Unexpected condition ' . $condition),
                };
                if (!$ok) {
                    return false;
                }
            }
            return true;
        });

        return array_values($rows);
    }

    private function makeManager(): LoyaltyPointsManager
    {
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturnCallback(function (): Select {
            $select = $this->createStub(Select::class);
            $state = (object) ['columns' => [], 'where' => [], 'order' => null, 'limit' => null];
            $select->method('from')->willReturnCallback(function (string $table, array $columns) use ($select, $state) {
                self::assertSame('ordo_loyalty_points_ledger', $table);
                $state->columns = $columns;
                return $select;
            });
            $select->method('where')->willReturnCallback(function (string $condition, $value = null) use ($select, $state) {
                $state->where[$condition] = $value;
                return $select;
            });
            $select->method('order')->willReturnCallback(function ($order) use ($select, $state) {
                $state->order = $order;
                return $select;
            });
            $select->method('limit')->willReturnCallback(function ($limit) use ($select, $state) {
                $state->limit = $limit;
                return $select;
            });
            $this->selects[spl_object_id($select)] = $state;
            return $select;
        });

        $connection->method('fetchCol')->willReturnCallback(function (Select $select): array {
            $state = $this->selects[spl_object_id($select)];
            self::assertSame(['customer_id'], $state->columns);
            self::assertSame('created_at ASC', $state->order);
            $rows = $this->matching($state->where);
            usort($rows, static fn (array $a, array $b): int => [$a['created_at'], $a['entity_id']] <=> [$b['created_at'], $b['entity_id']]);
            $this->events[] = 'page';
            // A broken run that never marks rows would read the same full page forever: fail fast.
            if (count(array_keys($this->events, 'page', true)) > 3) {
                throw new \LogicException('Read more pages than the ledger has.');
            }
            return array_map(
                static fn (array $row): string => (string) $row['customer_id'],
                array_slice($rows, 0, $state->limit)
            );
        });

        $connection->method('fetchAll')->willReturnCallback(function (Select $select): array {
            $state = $this->selects[spl_object_id($select)];
            self::assertSame(['entity_id', 'points_delta', 'created_at'], $state->columns);
            self::assertSame(['created_at ASC', 'entity_id ASC'], $state->order);
            $rows = $this->matching($state->where);
            usort($rows, static fn (array $a, array $b): int => [$a['created_at'], $a['entity_id']] <=> [$b['created_at'], $b['entity_id']]);
            return array_map(static fn (array $row): array => [
                'entity_id' => (string) $row['entity_id'],
                'points_delta' => (string) $row['points_delta'],
                'created_at' => $row['created_at'],
            ], $rows);
        });

        $connection->method('fetchOne')->willReturnCallback(function ($query, $bind = []) {
            if (is_string($query)) {
                self::assertSame('SELECT GET_LOCK(?, 5)', $query);
                $customerId = (int) substr($bind[0], strlen('ordo_loyalty_redeem_customer_'));
                self::assertSame('ordo_loyalty_redeem_customer_' . $customerId, $bind[0]);
                $this->events[] = 'lock ' . $customerId;
                return in_array($customerId, $this->lockedCustomers, true) ? '0' : '1';
            }
            $state = $this->selects[spl_object_id($query)];
            self::assertSame(['SUM(points_delta)'], $state->columns);
            $rows = $this->matching($state->where);
            return $rows === [] ? null : (string) array_sum(array_column($rows, 'points_delta'));
        });

        $connection->method('insert')->willReturnCallback(function (string $table, array $row): int {
            if (in_array($row['customer_id'], $this->failingCustomers, true)) {
                throw new \RuntimeException('insert failed');
            }
            $id = count($this->ledger) + 1;
            $this->ledger[$id] = ['entity_id' => $id, 'expired_at' => null] + $row;
            return 1;
        });

        $connection->method('update')->willReturnCallback(function (string $table, array $data, array $where): int {
            self::assertSame(['expired_at'], array_keys($data));
            self::assertSame(['entity_id IN (?)'], array_keys($where));
            foreach ($where['entity_id IN (?)'] as $id) {
                $this->ledger[$id]['expired_at'] = $data['expired_at'];
            }
            return count($where['entity_id IN (?)']);
        });

        $connection->method('beginTransaction')->willReturnCallback(function () use ($connection) {
            $this->events[] = 'begin';
            $this->snapshot = $this->ledger;
            return $connection;
        });
        $connection->method('commit')->willReturnCallback(function () use ($connection) {
            $this->events[] = 'commit';
            return $connection;
        });
        $connection->method('rollBack')->willReturnCallback(function () use ($connection) {
            $this->events[] = 'rollback';
            $this->ledger = $this->snapshot;
            return $connection;
        });
        $connection->method('query')->willReturnCallback(function (string $sql, array $bind) {
            self::assertSame('SELECT RELEASE_LOCK(?)', $sql);
            $this->events[] = 'release ' . substr($bind[0], strlen('ordo_loyalty_redeem_customer_'));
            return $this->createStub(\Zend_Db_Statement_Interface::class);
        });

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnArgument(0);

        $logger = $this->createStub(LoggerInterface::class);
        foreach (['warning', 'error'] as $level) {
            $logger->method($level)->willReturnCallback(function (string $message) use ($level): void {
                $this->logs[] = [$level, $message];
            });
        }

        return new LoyaltyPointsManager(
            $resourceConnection,
            $this->createStub(Config::class),
            $this->createStub(CouponGenerator::class),
            $logger,
            $this->createStub(CustomerStoreFilter::class)
        );
    }

    /**
     * The bug this fixes: earn 100, redeem all 100, earn 50 recently - the old earn row was used
     * up by the redemption, so its expiry must not take the fresh 50.
     */
    public function testAnOldEarnRowAlreadyUsedByARedemptionExpiresNothing(): void
    {
        $this->addRow(7, 'earn', 100, 400);
        $this->addRow(7, 'redeem', -100, 350);
        $this->addRow(7, 'earn', 50, 10);

        $this->makeManager()->expireOldEarnedPoints(365);

        self::assertSame([], $this->expiredPoints(7));
        self::assertSame(50, $this->balance(7));
        self::assertNotNull($this->ledger[1]['expired_at']);
        self::assertNull($this->ledger[3]['expired_at']);
    }

    public function testExpiresWhatIsLeftOfOldRowsAboveTheFreshPointsOldestFirst(): void
    {
        $this->addRow(7, 'earn', 100, 500);
        $this->addRow(7, 'earn', 80, 400);
        $this->addRow(7, 'redeem', -60, 380);
        $this->addRow(7, 'earn', 30, 20);

        $this->makeManager()->expireOldEarnedPoints(365);

        // balance 150, fresh 30 -> 120 expirable: the first row's 100, then 20 of the second.
        self::assertSame([-100, -20], $this->expiredPoints(7));
        self::assertSame(30, $this->balance(7));
        self::assertNotNull($this->ledger[2]['expired_at']);
    }

    public function testAnAlreadyExpiredRowIsNotCountedAgain(): void
    {
        $this->addRow(7, 'earn', 100, 800, $this->daysAgo(400));
        $this->addRow(7, 'expire', -100, 400);
        $this->addRow(7, 'earn', 40, 370);

        $this->makeManager()->expireOldEarnedPoints(365);

        self::assertSame([-100, -40], $this->expiredPoints(7));
        self::assertSame(0, $this->balance(7));
    }

    public function testRowsInsideTheWindowStayUntouched(): void
    {
        $this->addRow(7, 'earn', 100, 364);

        $this->makeManager()->expireOldEarnedPoints(365);

        self::assertSame([], $this->expiredPoints(7));
        self::assertNull($this->ledger[1]['expired_at']);
        self::assertSame(['page'], $this->events);
    }

    public function testEachCustomerIsHandledInOneTransactionUnderTheRedemptionLock(): void
    {
        $this->addRow(7, 'earn', 10, 400);
        $this->addRow(8, 'earn', 20, 400);
        $this->addRow(7, 'earn', 5, 390);

        $this->makeManager()->expireOldEarnedPoints(365);

        self::assertSame([-10, -5], $this->expiredPoints(7));
        self::assertSame([-20], $this->expiredPoints(8));
        self::assertSame(
            ['page', 'lock 7', 'begin', 'commit', 'release 7', 'lock 8', 'begin', 'commit', 'release 8'],
            $this->events
        );
    }

    public function testReadsFurtherPagesWhileAPageIsFull(): void
    {
        self::assertSame(1000, LoyaltyPointsManager::EXPIRY_PAGE_SIZE);
        for ($customerId = 1; $customerId <= 1001; $customerId++) {
            $this->addRow($customerId, 'earn', 1, 400);
        }

        $this->makeManager()->expireOldEarnedPoints(365);

        self::assertSame(2, count(array_keys($this->events, 'page', true)));
        self::assertSame([-1], $this->expiredPoints(1001));
    }

    public function testABusyCustomerIsLeftForTheNextRunAndTheOthersStillExpire(): void
    {
        $this->lockedCustomers = [7];
        $this->addRow(7, 'earn', 10, 400);
        $this->addRow(8, 'earn', 20, 400);

        $this->makeManager()->expireOldEarnedPoints(365);

        self::assertSame([], $this->expiredPoints(7));
        self::assertNull($this->ledger[1]['expired_at']);
        self::assertSame([-20], $this->expiredPoints(8));
        self::assertSame([[
            'warning',
            'Ordo_Automation: could not acquire the points lock for customer #7 - their points expire on the next run.',
        ]], $this->logs);
    }

    public function testACustomerLeftForTheNextRunIsNotReadAgainOnTheFollowingPages(): void
    {
        $this->lockedCustomers = [7];
        for ($i = 0; $i < 1000; $i++) {
            $this->addRow(7, 'earn', 1, 500);
        }
        $this->addRow(8, 'earn', 20, 400);

        $this->makeManager()->expireOldEarnedPoints(365);

        self::assertSame([-20], $this->expiredPoints(8));
        self::assertSame(['page', 'lock 7', 'page', 'lock 8', 'begin', 'commit', 'release 8'], $this->events);
    }

    public function testAFailureRollsBackThatCustomerOnlyAndIsLogged(): void
    {
        $this->failingCustomers = [7];
        $this->addRow(7, 'earn', 10, 400);
        $this->addRow(8, 'earn', 20, 400);

        $this->makeManager()->expireOldEarnedPoints(365);

        self::assertSame([], $this->expiredPoints(7));
        self::assertNull($this->ledger[1]['expired_at']);
        self::assertSame([-20], $this->expiredPoints(8));
        self::assertContains('rollback', $this->events);
        self::assertContains('release 7', $this->events);
        self::assertSame([[
            'error',
            'Ordo_Automation: expiring loyalty points for customer #7 failed: insert failed',
        ]], $this->logs);
    }
}
