<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\ObjectManagerInterface;
use Ordo\Automation\Model\Clv\ClvCalculator;
use PHPUnit\Framework\TestCase;

/**
 * ClvCalculator::getAverageClvScore() (summed/counted by the database) must give the same number
 * the old "load every score, array_sum / count in PHP" path gives - against a real database,
 * both with the precomputed table populated and with it empty (live-compute fallback). The
 * precomputed table is shared state, so its rows are snapshotted in setUp() and restored in
 * tearDown().
 *
 * Run from the Magento root: vendor/bin/phpunit --bootstrap app/bootstrap.php
 * vendor/michalper/ordo/Test/Integration/ClvAverageScoreTest.php
 */
class ClvAverageScoreTest extends TestCase
{
    private static ObjectManagerInterface $objectManager;

    private ResourceConnection $resourceConnection;

    /** @var array<int, array<string, mixed>> */
    private array $storedRowsBackup = [];

    /** @var int[] */
    private array $customerIds = [];

    /** @var int[] */
    private array $orderIds = [];

    public static function setUpBeforeClass(): void
    {
        require_once BP . '/app/bootstrap.php';
        $bootstrap = Bootstrap::create(BP, $_SERVER);
        self::$objectManager = $bootstrap->getObjectManager();
        self::$objectManager->get(\Magento\Framework\App\State::class)->setAreaCode('adminhtml');
        self::$objectManager->get(\Magento\Framework\Registry::class)->register('isSecureArea', true);
    }

    protected function setUp(): void
    {
        $this->resourceConnection = self::$objectManager->get(ResourceConnection::class);
        $connection = $this->resourceConnection->getConnection();
        /** @var array<int, array<string, mixed>> $rows */
        $rows = $connection->fetchAll($connection->select()->from($this->scoreTable()));
        $this->storedRowsBackup = $rows;
    }

    protected function tearDown(): void
    {
        $connection = $this->resourceConnection->getConnection();

        foreach ($this->orderIds as $orderId) {
            $connection->delete($this->resourceConnection->getTableName('sales_order'), ['entity_id = ?' => $orderId]);
        }
        $this->orderIds = [];

        $customerRepository = self::$objectManager->get(\Magento\Customer\Api\CustomerRepositoryInterface::class);
        foreach ($this->customerIds as $customerId) {
            try {
                $customerRepository->deleteById($customerId);
            } catch (\Throwable) {
                // Already gone - nothing left to clean up.
            }
        }
        $this->customerIds = [];

        $connection->delete($this->scoreTable());
        foreach (array_chunk($this->storedRowsBackup, 500) as $chunk) {
            $connection->insertMultiple($this->scoreTable(), $chunk);
        }
    }

    private function scoreTable(): string
    {
        return $this->resourceConnection->getTableName('ordo_customer_clv_score');
    }

    /**
     * A fresh instance each time, so neither path is served from the other's in-process cache.
     */
    private function newCalculator(): ClvCalculator
    {
        return self::$objectManager->create(ClvCalculator::class);
    }

    private function createCustomer(): int
    {
        $customerRepository = self::$objectManager->get(\Magento\Customer\Api\CustomerRepositoryInterface::class);
        $customerFactory = self::$objectManager->get(\Magento\Customer\Api\Data\CustomerInterfaceFactory::class);

        $customer = $customerFactory->create();
        $customer->setEmail('ordo-clv-average-test-' . uniqid('', true) . '@example.test');
        $customer->setFirstname('Integration');
        $customer->setLastname('Test');
        $customer->setWebsiteId((int) self::$objectManager->get(\Magento\Store\Model\StoreManagerInterface::class)->getWebsite()->getId());

        $customerId = (int) $customerRepository->save($customer)->getId();
        $this->customerIds[] = $customerId;

        return $customerId;
    }

    private function createOrder(int $customerId, float $grandTotal, int $daysAgo): void
    {
        $connection = $this->resourceConnection->getConnection();
        $table = $this->resourceConnection->getTableName('sales_order');

        $connection->insert($table, [
            'customer_id' => $customerId,
            'grand_total' => $grandTotal,
            'base_grand_total' => $grandTotal,
            'state' => 'complete',
            'status' => 'complete',
            'store_id' => (int) self::$objectManager->get(\Magento\Store\Model\StoreManagerInterface::class)->getStore()->getId(),
            'created_at' => date('Y-m-d H:i:s', time() - $daysAgo * 86400),
            'increment_id' => 'ITEST-' . uniqid('', true),
        ]);
        $this->orderIds[] = (int) $connection->lastInsertId($table);
    }

    /**
     * What getAverageClvScore() returned before it was moved into the database.
     */
    private function oldAverage(): float
    {
        $scores = $this->newCalculator()->getClvScores();

        return $scores === [] ? 0.0 : array_sum($scores) / count($scores);
    }

    public function testMatchesTheOldPhpAverageWhenThePrecomputedTableIsPopulated(): void
    {
        $connection = $this->resourceConnection->getConnection();
        $first = $this->createCustomer();
        $second = $this->createCustomer();
        $third = $this->createCustomer();
        $deletedCustomerId = (int) $connection->fetchOne(
            $connection->select()->from($this->resourceConnection->getTableName('customer_entity'), 'MAX(entity_id)')
        ) + 100000;

        $connection->delete($this->scoreTable());
        $connection->insertMultiple($this->scoreTable(), [
            ['customer_id' => $first, 'clv_score' => 1234.5678],
            ['customer_id' => $second, 'clv_score' => 0.0],
            ['customer_id' => $third, 'clv_score' => 99.9999],
            // Stale row for a customer that no longer exists - both paths must ignore it.
            ['customer_id' => $deletedCustomerId, 'clv_score' => 1000000.0],
        ]);

        $average = $this->newCalculator()->getAverageClvScore();

        self::assertSame($this->oldAverage(), $average);
        self::assertSame((1234.5678 + 0.0 + 99.9999) / 3, $average);
    }

    public function testMatchesTheOldPhpAverageWhenThePrecomputedTableIsEmpty(): void
    {
        $bigSpender = $this->createCustomer();
        $this->createOrder($bigSpender, 900.0, 400);
        $this->createOrder($bigSpender, 450.0, 20);
        $occasional = $this->createCustomer();
        $this->createOrder($occasional, 35.0, 200);

        $this->resourceConnection->getConnection()->delete($this->scoreTable());

        $average = $this->newCalculator()->getAverageClvScore();

        self::assertSame($this->oldAverage(), $average);
        self::assertGreaterThan(0.0, $average);
    }
}
