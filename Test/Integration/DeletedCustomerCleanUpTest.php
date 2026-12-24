<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\CustomerInterfaceFactory;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\ObjectManagerInterface;
use Magento\Framework\Registry;
use Magento\Store\Model\StoreManagerInterface;
use Ordo\Automation\Cron\CleanUpDeletedCustomers;
use Ordo\Automation\Model\Gdpr\CustomerDataTableProvider;
use PHPUnit\Framework\TestCase;

/**
 * A real customer deleted through Magento, with a row in every table Ordo keeps customer data in.
 */
class DeletedCustomerCleanUpTest extends TestCase
{
    private static ObjectManagerInterface $objectManager;

    private AdapterInterface $connection;

    public static function setUpBeforeClass(): void
    {
        require_once BP . '/app/bootstrap.php';
        self::$objectManager = Bootstrap::create(BP, $_SERVER)->getObjectManager();
        self::$objectManager->get(State::class)->setAreaCode('adminhtml');
        self::$objectManager->get(Registry::class)->register('isSecureArea', true);
    }

    protected function setUp(): void
    {
        $this->connection = self::$objectManager->get(ResourceConnection::class)->getConnection();
        $this->connection->beginTransaction();
    }

    protected function tearDown(): void
    {
        $this->connection->rollBack();
    }

    public function testOnlyTheDeletedCustomersDataGoes(): void
    {
        $deleted = $this->createCustomer();
        $staying = $this->createCustomer();
        $tables = self::$objectManager->get(CustomerDataTableProvider::class)->getTables();
        $this->connection->query('SET FOREIGN_KEY_CHECKS = 0');
        foreach ([$deleted, $staying] as $customerId) {
            foreach ($tables as $table) {
                $this->fill($table, 'customer_id', $customerId);
            }
            $this->fill('ordo_referral', 'referrer_customer_id', $customerId);
        }
        $this->connection->query('SET FOREIGN_KEY_CHECKS = 1');

        self::$objectManager->get(CustomerRepositoryInterface::class)->deleteById($deleted);
        self::assertSame(1, $this->rows('ordo_deleted_customer', 'entity_id', $deleted));
        self::assertSame(1, $this->rows('ordo_message_log', 'customer_id', $deleted));

        self::$objectManager->get(CleanUpDeletedCustomers::class)->execute();

        foreach ($tables as $table) {
            $expected = in_array($table, CustomerDataTableProvider::RESULT_TABLES, true) ? 1 : 0;
            self::assertSame($expected, $this->rows($table, 'customer_id', $deleted), $table);
            self::assertSame(1, $this->rows($table, 'customer_id', $staying), $table);
        }
        self::assertSame(0, $this->rows('ordo_referral', 'referrer_customer_id', $deleted));
        self::assertSame(1, $this->rows('ordo_referral', 'referrer_customer_id', $staying));
        self::assertSame(0, $this->rows('ordo_deleted_customer', 'entity_id', $deleted));
    }

    private function rows(string $table, string $column, int $customerId): int
    {
        return (int) $this->connection->fetchOne(
            $this->connection->select()
                ->from($this->connection->getTableName($table), ['COUNT(*)'])
                ->where($column . ' = ?', $customerId)
        );
    }

    /**
     * One row with a made-up value in every column that needs one.
     */
    private function fill(string $table, string $customerColumn, int $customerId): void
    {
        $table = $this->connection->getTableName($table);
        $this->connection->delete($table, [$customerColumn . ' = ?' => $customerId]);
        $row = [$customerColumn => $customerId];
        foreach ($this->connection->describeTable($table) as $name => $column) {
            if (isset($row[$name]) || $column['IDENTITY'] || $column['NULLABLE'] || $column['DEFAULT'] !== null) {
                continue;
            }
            $row[$name] = match (true) {
                in_array($column['DATA_TYPE'], ['datetime', 'timestamp', 'date'], true) => '2026-01-01 00:00:00',
                str_contains($column['DATA_TYPE'], 'char'), str_contains($column['DATA_TYPE'], 'text')
                    => substr($customerId . $name, 0, (int) ($column['LENGTH'] ?: 32)),
                default => $customerId,
            };
        }
        $this->connection->insert($table, $row);
    }

    private function createCustomer(): int
    {
        $customer = self::$objectManager->get(CustomerInterfaceFactory::class)->create();
        $customer->setEmail('ordo-deleted-' . uniqid('', true) . '@example.test');
        $customer->setFirstname('Integration');
        $customer->setLastname('Test');
        $customer->setWebsiteId((int) self::$objectManager->get(StoreManagerInterface::class)->getWebsite()->getId());

        return (int) self::$objectManager->get(CustomerRepositoryInterface::class)->save($customer)->getId();
    }
}
