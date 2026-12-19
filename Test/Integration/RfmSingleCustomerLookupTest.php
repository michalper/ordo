<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\ObjectManagerInterface;
use Ordo\Automation\Model\Rfm\RfmCalculator;
use PHPUnit\Framework\TestCase;

/**
 * RfmCalculator::getPercentileRanksForCustomer() (one customer's row) must give exactly what the
 * whole-table getPercentileRanks() gives for that customer when the precomputed table is
 * populated, and null (no live whole-base ranking) when it is empty. The precomputed
 * table is shared state, so its rows are snapshotted in setUp() and restored in tearDown().
 *
 * Run from the Magento root: vendor/bin/phpunit --bootstrap app/bootstrap.php
 * vendor/michalper/ordo/Test/Integration/RfmSingleCustomerLookupTest.php
 */
class RfmSingleCustomerLookupTest extends TestCase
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
        return $this->resourceConnection->getTableName('ordo_customer_rfm_score');
    }

    /**
     * A fresh instance each time, so neither path is served from the other's in-process cache.
     */
    private function newCalculator(): RfmCalculator
    {
        return self::$objectManager->create(RfmCalculator::class);
    }

    private function createCustomer(): int
    {
        $customerRepository = self::$objectManager->get(\Magento\Customer\Api\CustomerRepositoryInterface::class);
        $customerFactory = self::$objectManager->get(\Magento\Customer\Api\Data\CustomerInterfaceFactory::class);

        $customer = $customerFactory->create();
        $customer->setEmail('ordo-rfm-lookup-test-' . uniqid('', true) . '@example.test');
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
     * @param int[] $customerIds
     */
    private function assertSingleLookupMatchesWholeTable(array $customerIds): void
    {
        $wholeTable = $this->newCalculator()->getPercentileRanks();
        $labelCalculator = $this->newCalculator();

        foreach ($customerIds as $customerId) {
            self::assertSame(
                $wholeTable[$customerId] ?? null,
                $this->newCalculator()->getPercentileRanksForCustomer($customerId),
                'customer ' . $customerId
            );
        }

        // getRfmScoreLabel() now goes through the single-customer path; its digits must still be
        // the quintiles of the whole-table ranks.
        foreach ($customerIds as $customerId) {
            $rank = $wholeTable[$customerId] ?? null;
            $expected = $rank === null ? null : sprintf(
                '%d%d%d',
                max(1, min(5, (int) ceil($rank['recency_percentile'] / 20))),
                max(1, min(5, (int) ceil($rank['frequency_percentile'] / 20))),
                max(1, min(5, (int) ceil($rank['monetary_percentile'] / 20)))
            );
            self::assertSame($expected, $labelCalculator->getRfmScoreLabel($customerId), 'label ' . $customerId);
        }
    }

    public function testMatchesTheWholeTableReadWhenThePrecomputedTableIsPopulated(): void
    {
        $connection = $this->resourceConnection->getConnection();
        $withRow = $this->createCustomer();
        $alsoWithRow = $this->createCustomer();
        $withoutRow = $this->createCustomer();
        $deletedCustomerId = (int) $connection->fetchOne(
            $connection->select()->from($this->resourceConnection->getTableName('customer_entity'), 'MAX(entity_id)')
        ) + 100000;

        $connection->delete($this->scoreTable());
        $connection->insertMultiple($this->scoreTable(), [
            $this->scoreRow($withRow, 87.5, 40.25, 12.0),
            $this->scoreRow($alsoWithRow, 0.0, 100.0, 59.99),
            // Stale row for a customer that no longer exists - both paths must ignore it.
            $this->scoreRow($deletedCustomerId, 100.0, 100.0, 100.0),
        ]);

        $this->assertSingleLookupMatchesWholeTable([$withRow, $alsoWithRow, $withoutRow, $deletedCustomerId]);
        self::assertSame(
            ['recency_percentile' => 87.5, 'frequency_percentile' => 40.25, 'monetary_percentile' => 12.0],
            $this->newCalculator()->getPercentileRanksForCustomer($withRow)
        );
        self::assertNull($this->newCalculator()->getPercentileRanksForCustomer($withoutRow));
    }

    /**
     * The RFM cron has not run yet: the single-customer lookup (used inside requests) answers
     * null instead of ranking the whole customer base live, and so does the RFM label.
     */
    public function testIsNullWhenThePrecomputedTableIsEmptyEvenWithOrders(): void
    {
        $bigSpender = $this->createCustomer();
        $this->createOrder($bigSpender, 900.0, 2);
        $this->createOrder($bigSpender, 450.0, 20);

        $this->resourceConnection->getConnection()->delete($this->scoreTable());

        self::assertNull($this->newCalculator()->getPercentileRanksForCustomer($bigSpender));
        self::assertNull($this->newCalculator()->getRfmScoreLabel($bigSpender));
    }

    /**
     * @return array<string, int|float>
     */
    private function scoreRow(int $customerId, float $recency, float $frequency, float $monetary): array
    {
        $quintile = static fn (float $p): int => max(1, min(5, (int) ceil($p / 20)));

        return [
            'customer_id' => $customerId,
            'recency_percentile' => $recency,
            'frequency_percentile' => $frequency,
            'monetary_percentile' => $monetary,
            'recency_quintile' => $quintile($recency),
            'frequency_quintile' => $quintile($frequency),
            'monetary_quintile' => $quintile($monetary),
        ];
    }
}
