<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Campaign\Condition;

/**
 * Params: {"amount": "200"}. Context must include "cart_subtotal" (float) - set by the
 * cart_abandoned and checkout_abandoned triggers (Cron\SendAbandonedCartReminders,
 * Cron\SendCheckoutAbandonmentReminders), which already passed it but had no condition reading
 * it. Lets a store run per-campaign value tiers on an abandoned cart, e.g. a bigger coupon only
 * above a given subtotal, instead of only the one global minimum-subtotal setting.
 */
class CartSubtotalAtLeast extends AbstractContextAmountAtLeast
{
    protected function contextKey(): string
    {
        return 'cart_subtotal';
    }

    protected function amountLabel(): string
    {
        return (string) __('Minimum cart subtotal');
    }
}
