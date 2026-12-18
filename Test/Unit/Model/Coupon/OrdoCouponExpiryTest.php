<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\Coupon;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Ordo\Automation\Model\Coupon\OrdoCouponExpiry;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
class OrdoCouponExpiryTest extends TestCase
{
    private AdapterInterface&MockObject $connection;

    /** @var array<int, array{mixed, mixed}> */
    private array $whereCalls = [];

    private OrdoCouponExpiry $expiry;

    protected function setUp(): void
    {
        $select = $this->createMock(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('joinInner')->willReturnSelf();
        $select->method('limit')->willReturnSelf();
        $select->method('where')->willReturnCallback(function ($condition, $value = null) use ($select) {
            $this->whereCalls[] = [$condition, $value];

            return $select;
        });

        $this->connection = $this->createMock(AdapterInterface::class);
        $this->connection->method('select')->willReturn($select);

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($this->connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $this->expiry = new OrdoCouponExpiry($resourceConnection);
    }

    public function testACodeWhoseOrdoExpiryHasPassedIsExpired(): void
    {
        $this->connection->method('fetchOne')->willReturn(gmdate('Y-m-d H:i:s', time() - 60));

        self::assertTrue($this->expiry->isExpired('QAEXP-1'));
        self::assertContains(['c.code = ?', 'QAEXP-1'], $this->whereCalls);
    }

    public function testACodeStillInsideItsValidityIsNotExpired(): void
    {
        $this->connection->method('fetchOne')->willReturn(gmdate('Y-m-d H:i:s', time() + 3600));

        self::assertFalse($this->expiry->isExpired('QAEXP-1'));
    }

    /**
     * A coupon Ordo never dated: its rule alone decides.
     */
    public function testACodeOrdoNeverDatedIsNeverExpired(): void
    {
        $this->connection->method('fetchOne')->willReturn(false);

        self::assertFalse($this->expiry->isExpired('SUMMER'));
    }

    public function testEachCodeIsLookedUpOncePerRequest(): void
    {
        $this->connection->expects(self::exactly(2))->method('fetchOne')->willReturn(false);

        $this->expiry->isExpired('A');
        $this->expiry->isExpired('A');
        $this->expiry->isExpired('B');
    }
}
