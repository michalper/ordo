<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\Campaign\Condition;

use Ordo\Automation\Model\Campaign\Condition\OrderTotalAtLeast;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class OrderTotalAtLeastTest extends TestCase
{
    private OrderTotalAtLeast $condition;

    protected function setUp(): void
    {
        $this->condition = new OrderTotalAtLeast();
    }

    public function testSatisfiedWhenOrderTotalMeetsThreshold(): void
    {
        self::assertTrue($this->condition->isSatisfied(['order_total' => 100.0], ['amount' => '100']));
    }

    public function testNotSatisfiedWhenOrderTotalIsBelowThreshold(): void
    {
        self::assertFalse($this->condition->isSatisfied(['order_total' => 99.99], ['amount' => '100']));
    }

    public function testNotSatisfiedWhenContextIsMissingOrderTotal(): void
    {
        self::assertFalse($this->condition->isSatisfied([], ['amount' => '100']));
    }

    /**
     * An order_total only ever exists in a single event's dispatch context - there's no standing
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

    #[DataProvider('readableAmounts')]
    public function testReadsTheAmountTheWayItIsTyped(mixed $amount, float $minimum): void
    {
        self::assertTrue($this->condition->isSatisfied(['order_total' => $minimum], ['amount' => $amount]));
        self::assertFalse($this->condition->isSatisfied(['order_total' => $minimum - 0.01], ['amount' => $amount]));
    }

    /**
     * @return array<string, array{mixed, float}>
     */
    public static function readableAmounts(): array
    {
        return [
            'number' => [500, 500.0],
            'plain' => ['500', 500.0],
            'decimal point' => ['500.50', 500.5],
            'more decimals' => ['0.125', 0.125],
            'decimal comma' => ['500,50', 500.5],
            'one decimal' => ['0,5', 0.5],
            'thousands' => ['1 000', 1000.0],
            'millions' => ['12 345 678,90', 12345678.9],
            'thousands with a decimal point' => ['1 000.50', 1000.5],
            'non-breaking space' => ["1\u{00A0}000,50", 1000.5],
            'narrow non-breaking space' => ["1\u{202F}000", 1000.0],
            'spaces around' => ["\u{00A0}500,00 ", 500.0],
        ];
    }

    #[DataProvider('blankAmounts')]
    public function testABlankAmountMeansNoMinimum(array $params): void
    {
        self::assertTrue($this->condition->isSatisfied(['order_total' => 0.0], $params));
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function blankAmounts(): array
    {
        return ['missing' => [[]], 'empty' => [['amount' => '']], 'spaces' => [['amount' => '  ']]];
    }

    #[DataProvider('unreadableAmounts')]
    public function testAnAmountThatIsNotAClearNumberMatchesNothing(mixed $amount): void
    {
        self::assertFalse($this->condition->isSatisfied(['order_total' => 1000000.0], ['amount' => $amount]));
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function unreadableAmounts(): array
    {
        return [
            'text' => ['abc'],
            'currency' => ['500 EUR'],
            'comma that could mean thousands' => ['1,000'],
            'two separators' => ['1.000,50'],
            'uneven groups' => ['1 00'],
            'group too long' => ['1 0000'],
            'first group too long' => ['1000 000'],
            'no digits after the comma' => ['500,'],
            'list' => [['500']],
        ];
    }
}
