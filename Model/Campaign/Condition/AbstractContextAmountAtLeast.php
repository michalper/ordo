<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Campaign\Condition;

use Ordo\Automation\Api\Campaign\BulkResolvableConditionInterface;
use Ordo\Automation\Api\Campaign\ConditionInterface;

/**
 * Shared shape of conditions that compare one amount carried in the triggering event's own
 * dispatch context (order_total, cart_subtotal) against params {"amount": "..."}. A missing
 * context key fails closed - the condition was attached to a trigger that doesn't carry it. A blank
 * amount means no minimum; one that can't be read as a number matches nothing.
 *
 * Such an amount only exists in a single event's context, never as a standing property of a
 * customer, so there is nothing for a segment to resolve against: resolveCustomerIds() always
 * matches nobody (see Segment\SegmentMemberResolver's docblock).
 */
abstract class AbstractContextAmountAtLeast implements ConditionInterface, BulkResolvableConditionInterface
{
    use ReadsAmountTrait;

    public function isSatisfied(array $context, array $params): bool
    {
        $amount = $context[$this->contextKey()] ?? null;
        if (!is_numeric($amount)) {
            return false;
        }

        $threshold = $params['amount'] ?? '';
        if (is_string($threshold) && trim($threshold) === '') {
            return true;
        }

        $threshold = $this->readAmount($threshold);

        return $threshold !== null && (float) $amount >= $threshold;
    }

    public function resolveCustomerIds(array $params): array
    {
        return [];
    }

    public function getParamFields(): array
    {
        return [
            ['name' => 'amount', 'label' => $this->amountLabel()],
        ];
    }

    abstract protected function contextKey(): string;

    abstract protected function amountLabel(): string;
}
