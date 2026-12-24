<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\ObjectManagerInterface;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\CreditLimitCalculator;
use PHPUnit\Framework\TestCase;

/**
 * Used credit from the real order tables. Runs in a transaction that is rolled back.
 */
class CreditLimitPaymentMethodsTest extends TestCase
{
    private static ObjectManagerInterface $objectManager;

    private AdapterInterface $connection;

    private int $customerId;

    public static function setUpBeforeClass(): void
    {
        require_once BP . '/app/bootstrap.php';
        self::$objectManager = Bootstrap::create(BP, $_SERVER)->getObjectManager();
    }

    protected function setUp(): void
    {
        $this->connection = self::$objectManager->get(ResourceConnection::class)->getConnection();
        $this->connection->beginTransaction();
        $this->customerId = $this->insert('customer_entity', ['email' => 'credit-methods@example.test']);
        $this->order('banktransfer', 300.0);
        $this->order('checkmo', 50.0);
        $this->order('card', 1000.0);
        $this->order('banktransfer', 7.0, 'canceled');
    }

    protected function tearDown(): void
    {
        $this->connection->rollBack();
    }

    public function testEveryMethodCountsWhenNoneIsChosen(): void
    {
        $this->assertUsed(1350.0, []);
    }

    public function testOnlyChosenMethodsCount(): void
    {
        $this->assertUsed(300.0, ['banktransfer']);
        $this->assertUsed(350.0, ['banktransfer', 'checkmo']);
    }

    /**
     * @param string[] $methods
     */
    private function assertUsed(float $expected, array $methods): void
    {
        $config = $this->createStub(Config::class);
        $config->method('getCreditLimitPaymentMethods')->willReturn($methods);
        $calculator = self::$objectManager->create(CreditLimitCalculator::class, ['config' => $config]);

        self::assertSame($expected, $calculator->getUsedCredit($this->customerId));
        self::assertSame(
            [$this->customerId => $expected],
            $calculator->getUsedCreditForCustomers([$this->customerId])
        );
    }

    private function order(string $method, float $due, string $state = 'new'): void
    {
        $this->insert('sales_order_payment', [
            'parent_id' => $this->insert('sales_order', [
                'customer_id' => $this->customerId,
                'state' => $state,
                'base_total_due' => $due,
            ]),
            'method' => $method,
        ]);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function insert(string $table, array $row): int
    {
        $this->connection->insert($this->connection->getTableName($table), $row);

        return (int) $this->connection->lastInsertId();
    }
}
