<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\ObjectManagerInterface;
use Ordo\Automation\Model\PriceWatch\PriceWatchSubscription;
use Ordo\Automation\Model\PriceWatch\PriceWatchSubscriptionManager;
use PHPUnit\Framework\TestCase;

/**
 * Real-DB coverage for PriceWatchSubscriptionManager::unregister()'s identity guard: an
 * anonymous unregisterOrdoPriceWatch call (no customer token, no visitorId) used to delete
 * whichever watch on that product came first, someone else's included.
 *
 * Run from the Magento root: vendor/bin/phpunit --bootstrap app/bootstrap.php
 * vendor/michalper/ordo/Test/Integration/PriceWatchUnregisterRequiresIdentityTest.php
 */
class PriceWatchUnregisterRequiresIdentityTest extends TestCase
{
    private const int PRODUCT_ID = 987654321;
    private const string WATCH_TYPE = PriceWatchSubscription::WATCH_TYPE_PRICE_DROP;

    private static ObjectManagerInterface $objectManager;

    public static function setUpBeforeClass(): void
    {
        require_once BP . '/app/bootstrap.php';
        $bootstrap = Bootstrap::create(BP, $_SERVER);
        self::$objectManager = $bootstrap->getObjectManager();
    }

    protected function setUp(): void
    {
        $this->connection()->insert($this->table(), [
            'customer_id' => 987654321,
            'product_id' => self::PRODUCT_ID,
            'watch_type' => self::WATCH_TYPE,
        ]);
        $this->connection()->insert($this->table(), [
            'visitor_id' => 'ordo-it-visitor',
            'product_id' => self::PRODUCT_ID,
            'watch_type' => self::WATCH_TYPE,
        ]);
    }

    protected function tearDown(): void
    {
        $this->connection()->delete($this->table(), ['product_id = ?' => self::PRODUCT_ID]);
    }

    public function testAnonymousUnregisterRemovesNoOnesWatch(): void
    {
        $manager = self::$objectManager->get(PriceWatchSubscriptionManager::class);

        $manager->unregister(self::PRODUCT_ID, self::WATCH_TYPE, null, null);
        $manager->unregister(self::PRODUCT_ID, self::WATCH_TYPE, null, null);

        self::assertSame(2, $this->watchCount());
    }

    public function testVisitorUnregisterRemovesOnlyTheirOwnWatch(): void
    {
        self::$objectManager->get(PriceWatchSubscriptionManager::class)
            ->unregister(self::PRODUCT_ID, self::WATCH_TYPE, null, 'ordo-it-visitor');

        self::assertSame(1, $this->watchCount());
        self::assertSame(0, $this->watchCount('visitor_id = ?', 'ordo-it-visitor'));
    }

    private function watchCount(?string $condition = null, ?string $value = null): int
    {
        $select = $this->connection()->select()
            ->from($this->table(), ['COUNT(*)'])
            ->where('product_id = ?', self::PRODUCT_ID);
        if ($condition !== null) {
            $select->where($condition, $value);
        }

        return (int) $this->connection()->fetchOne($select);
    }

    private function connection(): \Magento\Framework\DB\Adapter\AdapterInterface
    {
        return self::$objectManager->get(ResourceConnection::class)->getConnection();
    }

    private function table(): string
    {
        return self::$objectManager->get(ResourceConnection::class)->getTableName('ordo_price_watch_subscription');
    }
}
