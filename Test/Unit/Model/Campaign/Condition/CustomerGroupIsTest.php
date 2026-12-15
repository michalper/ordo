<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\Campaign\Condition;

use Magento\Customer\Model\Customer\Attribute\Source\GroupSourceLoggedInOnlyInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Ordo\Automation\Model\Campaign\Condition\CustomerGroupIs;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CustomerGroupIsTest extends TestCase
{
    private function makeCondition(?AdapterInterface $connection = null): CustomerGroupIs
    {
        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')
            ->willReturn($connection ?? $this->createStub(AdapterInterface::class));
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $groups = $this->createStub(GroupSourceLoggedInOnlyInterface::class);
        $groups->method('toOptionArray')->willReturn([
            ['value' => '1', 'label' => 'General'],
            ['value' => '2', 'label' => 'Wholesale'],
        ]);

        return new CustomerGroupIs($resourceConnection, $groups);
    }

    private function connectionReturning(string $method, mixed $value, ?array &$whereClauses = null): AdapterInterface
    {
        $whereClauses = [];
        $select = $this->createStub(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('where')->willReturnCallback(function (string $cond, mixed $bind) use (&$whereClauses, $select) {
            $whereClauses[] = [$cond, $bind];

            return $select;
        });

        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->method($method)->willReturn($value);

        return $connection;
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testSatisfiedWhenCustomerIsInTheSelectedGroup(): void
    {
        $connection = $this->connectionReturning('fetchOne', '2', $whereClauses);

        self::assertTrue($this->makeCondition($connection)->isSatisfied(['customer_id' => 42], ['group_id' => '2']));
        self::assertSame([['entity_id = ?', 42]], $whereClauses);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testNotSatisfiedWhenCustomerIsInAnotherGroup(): void
    {
        $connection = $this->connectionReturning('fetchOne', '1');

        self::assertFalse($this->makeCondition($connection)->isSatisfied(['customer_id' => 42], ['group_id' => '2']));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testNotSatisfiedWhenCustomerDoesNotExist(): void
    {
        $connection = $this->connectionReturning('fetchOne', false);

        self::assertFalse($this->makeCondition($connection)->isSatisfied(['customer_id' => 42], ['group_id' => '0x']));
        self::assertFalse($this->makeCondition($connection)->isSatisfied(['customer_id' => 42], ['group_id' => '2']));
    }

    /**
     * @return array<string, array{array<string, mixed>, array<string, mixed>}>
     */
    public static function invalidInputProvider(): array
    {
        return [
            'no customer' => [[], ['group_id' => '2']],
            'guest customer id 0' => [['customer_id' => 0], ['group_id' => '2']],
            'no group' => [['customer_id' => 42], []],
            'non-numeric group' => [['customer_id' => 42], ['group_id' => 'wholesale']],
            'guest group 0' => [['customer_id' => 42], ['group_id' => '0']],
        ];
    }

    /**
     * @param array<string, mixed> $context
     * @param array<string, mixed> $params
     */
    #[DataProvider('invalidInputProvider')]
    public function testInvalidInputFailsClosedWithoutQuerying(array $context, array $params): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects(self::never())->method('fetchOne');

        self::assertFalse($this->makeCondition($connection)->isSatisfied($context, $params));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testResolveCustomerIdsReturnsEveryCustomerInTheGroup(): void
    {
        $connection = $this->connectionReturning('fetchCol', ['3', '7'], $whereClauses);

        self::assertSame([3, 7], $this->makeCondition($connection)->resolveCustomerIds(['group_id' => '2']));
        self::assertSame([['group_id = ?', 2]], $whereClauses);
    }

    public function testResolveCustomerIdsWithInvalidGroupReturnsNothingWithoutQuerying(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects(self::never())->method('fetchCol');

        self::assertSame([], $this->makeCondition($connection)->resolveCustomerIds(['group_id' => '']));
    }

    public function testGetParamFieldsOffersTheStoresCustomerGroups(): void
    {
        $fields = $this->makeCondition()->getParamFields();

        self::assertSame(['group_id'], array_column($fields, 'name'));
        self::assertSame([1 => 'General', 2 => 'Wholesale'], $fields[0]['options']);
    }
}
