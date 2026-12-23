<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\Campaign\Condition;

use Ordo\Automation\Model\Campaign\Condition\CartSubtotalAtLeast;
use PHPUnit\Framework\TestCase;

class CartSubtotalAtLeastTest extends TestCase
{
    private CartSubtotalAtLeast $condition;

    protected function setUp(): void
    {
        $this->condition = new CartSubtotalAtLeast();
    }

    public function testSatisfiedWhenCartSubtotalMeetsThreshold(): void
    {
        self::assertTrue($this->condition->isSatisfied(['cart_subtotal' => 100.0], ['amount' => '100']));
    }

    public function testNotSatisfiedWhenCartSubtotalIsBelowThreshold(): void
    {
        self::assertFalse($this->condition->isSatisfied(['cart_subtotal' => 99.99], ['amount' => '100']));
    }

    public function testNotSatisfiedWhenContextIsMissingCartSubtotal(): void
    {
        self::assertFalse($this->condition->isSatisfied([], ['amount' => '100']));
    }

    /**
     * A cart_subtotal only ever exists in a single event's dispatch context - there's no standing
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

    public function testNonNumericSubtotalFailsClosed(): void
    {
        self::assertFalse($this->condition->isSatisfied(['cart_subtotal' => 'abc'], ['amount' => '1']));
    }

    public function testMissingThresholdMeansZeroAndAnUnreadableOneMatchesNothing(): void
    {
        self::assertTrue($this->condition->isSatisfied(['cart_subtotal' => 0.0], []));
        self::assertFalse($this->condition->isSatisfied(['cart_subtotal' => 5.0], ['amount' => 'x']));
    }
}
