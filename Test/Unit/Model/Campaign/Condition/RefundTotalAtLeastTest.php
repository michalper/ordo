<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\Campaign\Condition;

use Ordo\Automation\Model\Campaign\Condition\RefundTotalAtLeast;
use PHPUnit\Framework\TestCase;

class RefundTotalAtLeastTest extends TestCase
{
    private RefundTotalAtLeast $condition;

    protected function setUp(): void
    {
        $this->condition = new RefundTotalAtLeast();
    }

    public function testSatisfiedWhenRefundTotalMeetsThreshold(): void
    {
        self::assertTrue($this->condition->isSatisfied(['refund_total' => 100.0], ['amount' => '100']));
    }

    public function testNotSatisfiedWhenRefundTotalIsBelowThreshold(): void
    {
        self::assertFalse($this->condition->isSatisfied(['refund_total' => 99.99], ['amount' => '100']));
    }

    public function testNotSatisfiedWhenContextIsMissingRefundTotal(): void
    {
        self::assertFalse($this->condition->isSatisfied([], ['amount' => '100']));
    }

    /**
     * A refund_total only ever exists in a single event's dispatch context - there's no standing
     * property of a customer to resolve a segment's "currently matching" set against.
     */
    public function testResolveCustomerIdsAlwaysMatchesNobody(): void
    {
        self::assertSame([], $this->condition->resolveCustomerIds(['amount' => '100']));
    }

    public function testGetParamFieldsListsAmount(): void
    {
        self::assertSame(['amount'], array_column($this->condition->getParamFields(), 'name'));
    }

    public function testOrderTotalInContextDoesNotSatisfyIt(): void
    {
        self::assertFalse($this->condition->isSatisfied(['order_total' => 500.0], ['amount' => '100']));
    }

    public function testNonNumericRefundTotalFailsClosed(): void
    {
        self::assertFalse($this->condition->isSatisfied(['refund_total' => 'abc'], ['amount' => '1']));
    }

    public function testMissingThresholdMeansZeroAndAnUnreadableOneMatchesNothing(): void
    {
        self::assertTrue($this->condition->isSatisfied(['refund_total' => 0.0], []));
        self::assertFalse($this->condition->isSatisfied(['refund_total' => 5.0], ['amount' => 'x']));
    }
}
