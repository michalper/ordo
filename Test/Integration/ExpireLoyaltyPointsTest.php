<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\ObjectManagerInterface;
use Ordo\Automation\Model\LoyaltyPointsManager;
use PHPUnit\Framework\TestCase;

/**
 * Real DB coverage for LoyaltyPointsManager::expireOldEarnedPoints() (docs/adr/0122): ledger rows
 * inserted directly for customer ids no real customer has (the ledger has no customer FK), dated
 * more than 4000 days back so an expiry window of 3999 days touches only them.
 *
 * Run from the Magento root: vendor/bin/phpunit --bootstrap app/bootstrap.php
 * vendor/michalper/ordo/Test/Integration/ExpireLoyaltyPointsTest.php
 */
class ExpireLoyaltyPointsTest extends TestCase
{
    private const int CUSTOMER_SPENT = 2000000001;
    private const int CUSTOMER_PARTLY_SPENT = 2000000002;
    private const int EXPIRY_DAYS = 3999;

    private static ObjectManagerInterface $objectManager;

    public static function setUpBeforeClass(): void
    {
        require_once BP . '/app/bootstrap.php';
        self::$objectManager = Bootstrap::create(BP, $_SERVER)->getObjectManager();
        try {
            self::$objectManager->get(State::class)->setAreaCode('crontab');
        } catch (\Magento\Framework\Exception\LocalizedException) {
            // area already set by an earlier test in the same process
        }
    }

    protected function setUp(): void
    {
        $this->deleteRows();
    }

    protected function tearDown(): void
    {
        $this->deleteRows();
    }

    public function testPointsAlreadySpentExpireNothingAndFreshPointsStay(): void
    {
        $this->insert(self::CUSTOMER_SPENT, 'earn', 100, 4010);
        $this->insert(self::CUSTOMER_SPENT, 'redeem', -100, 4005);
        $this->insert(self::CUSTOMER_SPENT, 'earn', 50, 10);

        $this->manager()->expireOldEarnedPoints(self::EXPIRY_DAYS);

        self::assertSame([], $this->expired(self::CUSTOMER_SPENT));
        self::assertSame(50, $this->manager()->getBalance(self::CUSTOMER_SPENT));
        self::assertSame(1, $this->markedEarnRows(self::CUSTOMER_SPENT));
    }

    public function testTheUnspentPartOfOldPointsExpiresOldestFirst(): void
    {
        $this->insert(self::CUSTOMER_PARTLY_SPENT, 'earn', 100, 4020);
        $this->insert(self::CUSTOMER_PARTLY_SPENT, 'earn', 80, 4010);
        $this->insert(self::CUSTOMER_PARTLY_SPENT, 'redeem', -60, 4005);
        $this->insert(self::CUSTOMER_PARTLY_SPENT, 'earn', 30, 5);

        $this->manager()->expireOldEarnedPoints(self::EXPIRY_DAYS);

        self::assertSame([-100, -20], $this->expired(self::CUSTOMER_PARTLY_SPENT));
        self::assertSame(30, $this->manager()->getBalance(self::CUSTOMER_PARTLY_SPENT));
        self::assertSame(2, $this->markedEarnRows(self::CUSTOMER_PARTLY_SPENT));

        // A second run finds nothing left to do.
        $this->manager()->expireOldEarnedPoints(self::EXPIRY_DAYS);
        self::assertSame([-100, -20], $this->expired(self::CUSTOMER_PARTLY_SPENT));
    }

    public function testOnlyCustomersOfTheGivenStoreViewsAreHandled(): void
    {
        $resource = self::$objectManager->get(ResourceConnection::class);
        $connection = $resource->getConnection();
        $connection->beginTransaction();
        try {
            $customerIds = [];
            foreach ([0, 1] as $storeId) {
                $connection->insert($resource->getTableName('customer_entity'), [
                    'email' => uniqid('ordo-expiry-', true) . '@example.test',
                    'website_id' => $storeId,
                    'store_id' => $storeId,
                ]);
                $customerIds[$storeId] = (int) $connection->lastInsertId();
                $this->insert($customerIds[$storeId], 'earn', 100, 4010);
            }

            $this->manager()->expireOldEarnedPoints(self::EXPIRY_DAYS, [1]);

            self::assertSame([-100], $this->expired($customerIds[1]));
            self::assertSame([], $this->expired($customerIds[0]));
        } finally {
            $connection->rollBack();
        }
    }

    private function manager(): LoyaltyPointsManager
    {
        return self::$objectManager->get(LoyaltyPointsManager::class);
    }

    private function insert(int $customerId, string $type, int $points, int $daysAgo): void
    {
        $resource = self::$objectManager->get(ResourceConnection::class);
        $resource->getConnection()->insert($resource->getTableName('ordo_loyalty_points_ledger'), [
            'customer_id' => $customerId,
            'type' => $type,
            'points_delta' => $points,
            'created_at' => date('Y-m-d H:i:s', time() - $daysAgo * 86400),
        ]);
    }

    /**
     * @return list<int>
     */
    private function expired(int $customerId): array
    {
        $resource = self::$objectManager->get(ResourceConnection::class);
        $connection = $resource->getConnection();

        return array_map('intval', $connection->fetchCol(
            $connection->select()
                ->from($resource->getTableName('ordo_loyalty_points_ledger'), ['points_delta'])
                ->where('customer_id = ?', $customerId)
                ->where('type = ?', 'expire')
                ->order('entity_id ASC')
        ));
    }

    private function markedEarnRows(int $customerId): int
    {
        $resource = self::$objectManager->get(ResourceConnection::class);
        $connection = $resource->getConnection();

        return (int) $connection->fetchOne(
            $connection->select()
                ->from($resource->getTableName('ordo_loyalty_points_ledger'), ['COUNT(*)'])
                ->where('customer_id = ?', $customerId)
                ->where('type = ?', 'earn')
                ->where('expired_at IS NOT NULL')
        );
    }

    private function deleteRows(): void
    {
        $resource = self::$objectManager->get(ResourceConnection::class);
        $resource->getConnection()->delete(
            $resource->getTableName('ordo_loyalty_points_ledger'),
            ['customer_id IN (?)' => [self::CUSTOMER_SPENT, self::CUSTOMER_PARTLY_SPENT]]
        );
    }
}
