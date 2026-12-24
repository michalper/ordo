<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\Campaign\Condition;

use Ordo\Automation\Model\Campaign\Condition\OrderPlacedBy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class OrderPlacedByTest extends TestCase
{
    /**
     * @param array<string, mixed> $context
     */
    #[DataProvider('orders')]
    public function testWhoPlacedTheOrder(array $context, bool $guest, bool $customer): void
    {
        $condition = new OrderPlacedBy();

        self::assertSame($guest, $condition->isSatisfied($context, ['buyer' => 'guest']));
        self::assertSame($customer, $condition->isSatisfied($context, ['buyer' => 'customer']));
        self::assertFalse($condition->isSatisfied($context, ['buyer' => '']));
        self::assertFalse($condition->isSatisfied($context, []));
    }

    /**
     * @return array<string, array{array<string, mixed>, bool, bool}>
     */
    public static function orders(): array
    {
        return [
            'guest' => [['order_id' => 7, 'is_guest' => true], true, false],
            'customer' => [['order_id' => 7, 'customer_id' => 42], false, true],
            'guest, no order' => [['is_guest' => true], false, false],
            'customer, no order' => [['customer_id' => 42], false, false],
            'nobody known' => [['order_id' => 7], false, false],
        ];
    }

    public function testASegmentMatchesNobody(): void
    {
        self::assertSame([], (new OrderPlacedBy())->resolveCustomerIds(['buyer' => 'customer']));
    }

    public function testTheFormOffersBothKindsOfBuyer(): void
    {
        self::assertSame([[
            'name' => 'buyer',
            'label' => 'The order was placed',
            'options' => ['guest' => 'without an account', 'customer' => 'with an account'],
        ]], (new OrderPlacedBy())->getParamFields());
    }
}
