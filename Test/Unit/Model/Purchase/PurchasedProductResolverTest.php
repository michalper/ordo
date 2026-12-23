<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\Purchase;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Ordo\Automation\Model\Purchase\PurchasedProductResolver;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

class PurchasedProductResolverTest extends TestCase
{
    private function stubSelect(): Select
    {
        $select = $this->createStub(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('joinInner')->willReturnSelf();
        $select->method('where')->willReturnSelf();
        $select->method('distinct')->willReturnSelf();
        $select->method('columns')->willReturnSelf();

        return $select;
    }

    private function stubResourceConnection(AdapterInterface $connection): ResourceConnection
    {
        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        return $resourceConnection;
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testHasPurchasedSkuReturnsTrueWhenCountIsPositive(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($this->stubSelect());
        $connection->method('fetchOne')->willReturnOnConsecutiveCalls('7', '2');

        $resolver = new PurchasedProductResolver($this->stubResourceConnection($connection));

        self::assertTrue($resolver->hasPurchasedSku(42, '24-MB01'));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testHasPurchasedSkuReturnsFalseWhenCountIsZero(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($this->stubSelect());
        $connection->method('fetchOne')->willReturnOnConsecutiveCalls('7', '0');

        $resolver = new PurchasedProductResolver($this->stubResourceConnection($connection));

        self::assertFalse($resolver->hasPurchasedSku(42, '24-MB01'));
    }

    /**
     * An SKU that is not in the catalog must not match order lines with product id 0.
     */
    #[AllowMockObjectsWithoutExpectations]
    #[TestWith(['7', "oi.sku = 'SHIRT' OR oi.product_id = 7"])]
    #[TestWith([false, "oi.sku = 'SHIRT'"])]
    public function testTheOrderLineIsFoundByTheProductAndByTheSku(string|false $productId, string $condition): void
    {
        $where = [];
        $select = $this->createStub(Select::class);
        foreach (['from', 'joinInner', 'distinct', 'columns'] as $method) {
            $select->method($method)->willReturnSelf();
        }
        $select->method('where')->willReturnCallback(
            static function (string $condition, mixed $value = null) use (&$where, $select): Select {
                $where[] = [$condition, $value];

                return $select;
            }
        );
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->method('fetchOne')->willReturn($productId);
        $connection->method('fetchCol')->willReturn(['1']);
        $connection->method('quoteInto')->willReturnCallback(
            static fn (string $text, mixed $value): string => str_replace('?', var_export($value, true), $text)
        );
        $resolver = new PurchasedProductResolver($this->stubResourceConnection($connection));
        $line = [$condition, null];

        $resolver->hasPurchasedSku(42, 'SHIRT');
        self::assertContains(['sku = ?', 'SHIRT'], $where);
        self::assertContains($line, $where);

        $where = [];
        $resolver->getCustomerIdsWhoPurchasedSku('SHIRT');
        self::assertContains(['sku = ?', 'SHIRT'], $where);
        self::assertContains($line, $where);
    }

    public function testHasPurchasedSkuFailsClosedOnInvalidInputWithoutQuerying(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects(self::never())->method('select');

        $resolver = new PurchasedProductResolver($this->stubResourceConnection($connection));

        self::assertFalse($resolver->hasPurchasedSku(0, '24-MB01'));
        self::assertFalse($resolver->hasPurchasedSku(42, ''));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetCustomerIdsWhoPurchasedSkuReturnsIntArray(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($this->stubSelect());
        $connection->method('fetchCol')->willReturn(['1', '2']);

        $resolver = new PurchasedProductResolver($this->stubResourceConnection($connection));

        self::assertSame([1, 2], $resolver->getCustomerIdsWhoPurchasedSku('24-MB01'));
    }

    public function testGetCustomerIdsWhoPurchasedSkuReturnsEmptyForBlankSkuWithoutQuerying(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects(self::never())->method('select');

        $resolver = new PurchasedProductResolver($this->stubResourceConnection($connection));

        self::assertSame([], $resolver->getCustomerIdsWhoPurchasedSku(''));
    }

    public function testHasPurchasedInCategoryFailsClosedOnInvalidInputWithoutQuerying(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects(self::never())->method('select');

        $resolver = new PurchasedProductResolver($this->stubResourceConnection($connection));

        self::assertFalse($resolver->hasPurchasedInCategory(0, 15));
        self::assertFalse($resolver->hasPurchasedInCategory(42, 0));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testHasPurchasedInCategoryLooksForOneMatchingOrderLineInOneQuery(): void
    {
        $calls = [];
        $select = $this->createStub(Select::class);
        foreach (['from', 'joinInner', 'where', 'limit'] as $method) {
            $select->method($method)->willReturnCallback(
                static function (mixed ...$args) use (&$calls, $select, $method): Select {
                    $calls[$method][] = array_slice($args, 0, 2);

                    return $select;
                }
            );
        }
        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects(self::once())->method('select')->willReturn($select);
        $connection->expects(self::never())->method('fetchCol');
        $connection->expects(self::once())->method('fetchOne')->with($select)->willReturn('1');

        $resolver = new PurchasedProductResolver($this->stubResourceConnection($connection));

        self::assertTrue($resolver->hasPurchasedInCategory(42, 15));
        self::assertSame(['o' => 'sales_order'], $calls['from'][0][0] ?? null);
        self::assertSame([
            [['oi' => 'sales_order_item'], 'oi.order_id = o.entity_id'],
            [['assigned' => 'catalog_category_product'], 'assigned.product_id = oi.product_id'],
            [['descendant' => 'catalog_category_entity'], 'descendant.entity_id = assigned.category_id'],
            [
                ['target' => 'catalog_category_entity'],
                "descendant.path = target.path OR descendant.path LIKE CONCAT(target.path, '/%')",
            ],
        ], $calls['joinInner'] ?? null);
        self::assertSame(
            [['o.customer_id = ?', 42], ['o.state != ?', 'canceled'], ['target.entity_id = ?', 15]],
            $calls['where'] ?? null
        );
        self::assertSame(1, $calls['limit'][0][0] ?? null);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testHasPurchasedInCategoryReturnsFalseWithoutAMatch(): void
    {
        $select = $this->stubSelect();
        $select->method('limit')->willReturnSelf();
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->method('fetchOne')->willReturn(false);

        $resolver = new PurchasedProductResolver($this->stubResourceConnection($connection));

        self::assertFalse($resolver->hasPurchasedInCategory(42, 15));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetCustomerIdsWhoPurchasedInCategoryReturnsEmptyWhenSubtreeHasNoProducts(): void
    {
        // A genuinely valid category id whose subtree resolves to zero product ids must short-circuit
        // to [] without ever running the customer-ids query.
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($this->stubSelect());
        $connection->expects(self::once())->method('fetchCol')->willReturn([]);
        $connection->expects(self::never())->method('fetchOne');

        $resolver = new PurchasedProductResolver($this->stubResourceConnection($connection));

        self::assertSame([], $resolver->getCustomerIdsWhoPurchasedInCategory(15));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetCustomerIdsWhoPurchasedInCategoryReturnsIntArray(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($this->stubSelect());
        $connection->method('fetchCol')->willReturnOnConsecutiveCalls([15], [100], ['3', '4']);

        $resolver = new PurchasedProductResolver($this->stubResourceConnection($connection));

        self::assertSame([3, 4], $resolver->getCustomerIdsWhoPurchasedInCategory(15));
    }

    public function testGetCustomerIdsWhoPurchasedInCategoryFailsClosedOnInvalidCategoryIdWithoutQuerying(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects(self::never())->method('select');

        $resolver = new PurchasedProductResolver($this->stubResourceConnection($connection));

        self::assertSame([], $resolver->getCustomerIdsWhoPurchasedInCategory(0));
    }
}
