<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Campaign\Condition;

/**
 * Params: {"amount": "500"}. Context must include "order_total" (float) - set by order_placed.
 */
class OrderTotalAtLeast extends AbstractContextAmountAtLeast
{
    protected function contextKey(): string
    {
        return 'order_total';
    }

    protected function amountLabel(): string
    {
        return (string) __('Minimum order total');
    }
}
