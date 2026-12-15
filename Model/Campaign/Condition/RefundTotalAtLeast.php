<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Campaign\Condition;

/**
 * Params: {"amount": "50"}. Context must include "refund_total" (float) - the credit memo's own
 * total, set by the order_refunded trigger (Observer\DispatchOrderRefundedCampaigns), which
 * already passed it but had no condition reading it. Deliberately not "order_total": a 10.00
 * partial refund on a 500.00 order must not satisfy "refund of at least 100".
 */
class RefundTotalAtLeast extends AbstractContextAmountAtLeast
{
    protected function contextKey(): string
    {
        return 'refund_total';
    }

    protected function amountLabel(): string
    {
        return (string) __('Minimum refund total');
    }
}
