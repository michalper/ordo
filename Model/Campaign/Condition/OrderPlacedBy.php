<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Campaign\Condition;

use Ordo\Automation\Api\Campaign\BulkResolvableConditionInterface;
use Ordo\Automation\Api\Campaign\ConditionInterface;
use Ordo\Automation\Model\Campaign\OrderContext;

/**
 * Params: {"buyer": "guest"|"customer"}. Whether the order that started the campaign was placed
 * without an account. Matches nothing when no order started the campaign, or for any other value.
 *
 * It asks about one order, not about a customer, so a segment can't use it (same as OrderTotalAtLeast).
 */
class OrderPlacedBy implements ConditionInterface, BulkResolvableConditionInterface
{
    private const string GUEST = 'guest';
    private const string CUSTOMER = 'customer';

    public function isSatisfied(array $context, array $params): bool
    {
        if (!isset($context['order_id'])) {
            return false;
        }

        return match ($params['buyer'] ?? null) {
            self::GUEST => ($context[OrderContext::IS_GUEST] ?? false) === true,
            self::CUSTOMER => isset($context['customer_id']),
            default => false,
        };
    }

    public function resolveCustomerIds(array $params): array
    {
        return [];
    }

    public function getParamFields(): array
    {
        return [
            [
                'name' => 'buyer',
                'label' => (string) __('The order was placed'),
                'options' => [
                    self::GUEST => (string) __('without an account'),
                    self::CUSTOMER => (string) __('with an account'),
                ],
            ],
        ];
    }
}
