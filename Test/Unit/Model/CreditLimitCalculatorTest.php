<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model;

use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Framework\Api\AttributeInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\CreditLimitCalculator;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CreditLimitCalculatorTest extends TestCase
{
    private function config(string ...$methods): Config
    {
        $config = $this->createStub(Config::class);
        $config->method('getCreditLimitPaymentMethods')->willReturn($methods);

        return $config;
    }

    private function makeSelect(): Select
    {
        $select = $this->createStub(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('where')->willReturnSelf();
        $select->method('joinInner')->willReturnSelf();
        $select->method('group')->willReturnSelf();

        return $select;
    }

    private function makeConnectionMock(): AdapterInterface
    {
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());

        return $connection;
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetCreditLimitReturnsAttributeValue(): void
    {
        $customer = $this->createStub(CustomerInterface::class);
        $attribute = $this->createStub(AttributeInterface::class);
        $attribute->method('getValue')->willReturn('5000');
        $customer->method('getCustomAttribute')->willReturn($attribute);

        $customerRepository = $this->createMock(CustomerRepositoryInterface::class);
        $customerRepository->method('getById')->willReturnMap([[42, $customer]]);

        $calculator = new CreditLimitCalculator($this->createStub(ResourceConnection::class), $customerRepository, $this->config());

        self::assertSame(5000.0, $calculator->getCreditLimit(42));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetCreditLimitReturnsZeroWhenAttributeMissing(): void
    {
        $customer = $this->createStub(CustomerInterface::class);
        $customer->method('getCustomAttribute')->willReturn(null);

        $customerRepository = $this->createMock(CustomerRepositoryInterface::class);
        $customerRepository->method('getById')->willReturn($customer);

        $calculator = new CreditLimitCalculator($this->createStub(ResourceConnection::class), $customerRepository, $this->config());

        self::assertSame(0.0, $calculator->getCreditLimit(42));
    }

    public function testGetUsedCreditSumsTotalDue(): void
    {
        $connection = $this->makeConnectionMock();
        $connection->method('fetchOne')->willReturn('1250.50');

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $calculator = new CreditLimitCalculator($resourceConnection, $this->createStub(CustomerRepositoryInterface::class), $this->config());

        self::assertSame(1250.5, $calculator->getUsedCredit(42));
    }

    /**
     * Regression test: a customer can have orders placed under more than one currency (e.g.
     * after a website/currency change) - summing order-currency total_due across those orders
     * would mix currencies into one meaningless number, so the query must sum base_total_due.
     */
    public function testGetUsedCreditSumsBaseTotalDueNotOrderCurrencyTotalDue(): void
    {
        $select = $this->createMock(Select::class);
        $select->expects(self::once())
            ->method('from')
            ->with('sales_order', 'SUM(base_total_due)')
            ->willReturnSelf();
        $select->method('where')->willReturnSelf();

        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->method('fetchOne')->willReturn('1250.50');

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $calculator = new CreditLimitCalculator($resourceConnection, $this->createStub(CustomerRepositoryInterface::class), $this->config());

        self::assertSame(1250.5, $calculator->getUsedCredit(42));
    }

    /**
     * Same regression as testGetUsedCreditSumsBaseTotalDueNotOrderCurrencyTotalDue(), for the
     * batched getUsedCreditForCustomers() variant.
     */
    public function testGetUsedCreditForCustomersSumsBaseTotalDueNotOrderCurrencyTotalDue(): void
    {
        $select = $this->createMock(Select::class);
        $select->expects(self::once())
            ->method('from')
            ->with('sales_order', ['customer_id', 'SUM(base_total_due)'])
            ->willReturnSelf();
        $select->method('where')->willReturnSelf();
        $select->method('group')->willReturnSelf();

        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->method('fetchPairs')->willReturn(['5' => '850.5']);

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $calculator = new CreditLimitCalculator($resourceConnection, $this->createStub(CustomerRepositoryInterface::class), $this->config());

        self::assertSame([5 => 850.5], $calculator->getUsedCreditForCustomers([5]));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetUtilizationPercentReturnsZeroWhenNoLimit(): void
    {
        $customer = $this->createStub(CustomerInterface::class);
        $customer->method('getCustomAttribute')->willReturn(null);

        $customerRepository = $this->createMock(CustomerRepositoryInterface::class);
        $customerRepository->method('getById')->willReturn($customer);

        $calculator = new CreditLimitCalculator($this->createStub(ResourceConnection::class), $customerRepository, $this->config());

        self::assertSame(0.0, $calculator->getUtilizationPercent(42));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetUtilizationPercentComputesRatio(): void
    {
        $customer = $this->createStub(CustomerInterface::class);
        $attribute = $this->createStub(AttributeInterface::class);
        $attribute->method('getValue')->willReturn('1000');
        $customer->method('getCustomAttribute')->willReturn($attribute);

        $customerRepository = $this->createMock(CustomerRepositoryInterface::class);
        $customerRepository->method('getById')->willReturn($customer);

        $connection = $this->makeConnectionMock();
        $connection->method('fetchOne')->willReturn('500');

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $calculator = new CreditLimitCalculator($resourceConnection, $customerRepository, $this->config());

        self::assertSame(50.0, $calculator->getUtilizationPercent(42));
    }

    /**
     * @return array<string, array{string, string, float, bool}>
     */
    public static function ordersAgainstTheLimit(): array
    {
        return [
            'below the limit' => ['1000', '400', 599.99, false],
            'exactly the whole limit' => ['1000', '400', 600.0, false],
            'exact despite float rounding' => ['0.3', '0.1', 0.2, false],
            'one cent over' => ['1000', '400', 600.01, true],
            'small excess over a large limit' => ['1000000', '999990', 11.0, true],
            'one large order, nothing used yet' => ['1000', '0', 50000.0, true],
            'no limit set' => ['0', '0', 50000.0, false],
        ];
    }

    #[DataProvider('ordersAgainstTheLimit')]
    #[AllowMockObjectsWithoutExpectations]
    public function testWouldExceedLimit(string $limit, string $used, float $order, bool $expected): void
    {
        $customer = $this->createStub(CustomerInterface::class);
        $attribute = $this->createStub(AttributeInterface::class);
        $attribute->method('getValue')->willReturn($limit);
        $customer->method('getCustomAttribute')->willReturn($attribute);

        $customerRepository = $this->createMock(CustomerRepositoryInterface::class);
        $customerRepository->method('getById')->willReturn($customer);

        $connection = $this->makeConnectionMock();
        $connection->method('fetchOne')->willReturn($used);

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $calculator = new CreditLimitCalculator($resourceConnection, $customerRepository, $this->config());

        self::assertSame($expected, $calculator->wouldExceedLimit(42, $order));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetCreditLimitFromCustomerReturnsAttributeValueWithoutAnEavRoundTrip(): void
    {
        $customer = $this->createStub(CustomerInterface::class);
        $attribute = $this->createStub(AttributeInterface::class);
        $attribute->method('getValue')->willReturn('5000');
        $customer->method('getCustomAttribute')->willReturn($attribute);

        $customerRepository = $this->createMock(CustomerRepositoryInterface::class);
        $customerRepository->expects(self::never())->method('getById');

        $calculator = new CreditLimitCalculator($this->createStub(ResourceConnection::class), $customerRepository, $this->config());

        self::assertSame(5000.0, $calculator->getCreditLimitFromCustomer($customer));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetCreditLimitFromCustomerReturnsZeroWhenAttributeMissing(): void
    {
        $customer = $this->createStub(CustomerInterface::class);
        $customer->method('getCustomAttribute')->willReturn(null);

        $calculator = new CreditLimitCalculator(
            $this->createStub(ResourceConnection::class),
            $this->createStub(CustomerRepositoryInterface::class),
            $this->config()
        );

        self::assertSame(0.0, $calculator->getCreditLimitFromCustomer($customer));
    }

    public function testGetUsedCreditForCustomersReturnsEmptyArrayForEmptyInput(): void
    {
        $resourceConnection = $this->createMock(ResourceConnection::class);
        $resourceConnection->expects(self::never())->method('getConnection');

        $calculator = new CreditLimitCalculator($resourceConnection, $this->createStub(CustomerRepositoryInterface::class), $this->config());

        self::assertSame([], $calculator->getUsedCreditForCustomers([]));
    }

    public function testGetUsedCreditForCustomersReturnsOneRowPerCustomerFromASingleQuery(): void
    {
        $connection = $this->makeConnectionMock();
        $connection->method('fetchPairs')->willReturn(['5' => '850.5', '9' => '0']);

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $calculator = new CreditLimitCalculator($resourceConnection, $this->createStub(CustomerRepositoryInterface::class), $this->config());

        self::assertSame([5 => 850.5, 9 => 0.0], $calculator->getUsedCreditForCustomers([5, 9]));
    }

    public function testGetCreditLimitsByCustomerReturnsEmptyWhenAttributeMissing(): void
    {
        $connection = $this->makeConnectionMock();
        $connection->method('fetchOne')->willReturn(false);

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $calculator = new CreditLimitCalculator($resourceConnection, $this->createStub(CustomerRepositoryInterface::class), $this->config());

        self::assertSame([], $calculator->getCreditLimitsByCustomer());
    }

    public function testGetCreditLimitsByCustomerReturnsLimitPerCustomerId(): void
    {
        $select = $this->createMock(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('where')->willReturnSelf();
        // Customer id first, then the limit - fetchPairs() keys on the first column.
        $select->expects(self::once())->method('joinInner')
            ->with(self::anything(), self::anything(), ['entity_id', 'value'])->willReturnSelf();
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->method('fetchOne')->willReturn('9');
        $connection->method('fetchPairs')->willReturn(['01' => '5000.0000', '3' => '250.5000']);

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $calculator = new CreditLimitCalculator($resourceConnection, $this->createStub(CustomerRepositoryInterface::class), $this->config());

        self::assertSame([1 => 5000.0, 3 => 250.5], $calculator->getCreditLimitsByCustomer());
    }

    public function testUsedCreditCountsOnlyTheChosenPaymentMethods(): void
    {
        $filters = [];
        $select = $this->createMock(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('group')->willReturnSelf();
        $select->expects(self::exactly(2))->method('joinInner')->with(
            ['payment' => 'pre_sales_order_payment'],
            'payment.parent_id = pre_sales_order.entity_id',
            []
        )->willReturnSelf();
        $select->method('where')->willReturnCallback(
            function (string $condition, mixed $value) use (&$filters, $select): Select {
                $filters[$condition] = $value;

                return $select;
            }
        );
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->method('fetchOne')->willReturn('10');
        $connection->method('fetchPairs')->willReturn(['42' => '10']);
        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => 'pre_' . $t);
        $calculator = new CreditLimitCalculator(
            $resourceConnection,
            $this->createStub(CustomerRepositoryInterface::class),
            $this->config('banktransfer', 'checkmo')
        );

        self::assertSame(10.0, $calculator->getUsedCredit(42));
        self::assertSame(['banktransfer', 'checkmo'], $filters['payment.method IN (?)']);
        $filters = [];
        self::assertSame([42 => 10.0], $calculator->getUsedCreditForCustomers([42]));
        self::assertSame(['banktransfer', 'checkmo'], $filters['payment.method IN (?)']);
    }

    public function testAMethodIsCoveredWhenChosenOrUnknownOrNoneIsChosen(): void
    {
        $covered = fn (?string $method, string ...$chosen): bool => (new CreditLimitCalculator(
            $this->createStub(ResourceConnection::class),
            $this->createStub(CustomerRepositoryInterface::class),
            $this->config(...$chosen)
        ))->isPaymentMethodCovered($method);

        self::assertTrue($covered('card'));
        self::assertTrue($covered('banktransfer', 'banktransfer'));
        self::assertFalse($covered('card', 'banktransfer'));
        self::assertTrue($covered(null, 'banktransfer'));
        self::assertTrue($covered('', 'banktransfer'));
    }
}
