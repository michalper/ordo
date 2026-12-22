<?php
declare(strict_types=1);

namespace Ordo\Automation\Model;

/**
 * The shared part of CampaignOutcomeLogger::markActed() and TriggerOutcomeLogger::markActed():
 * credits a customer's not yet credited sends within the lookback window to one order. The using
 * class needs a `resourceConnection` property.
 */
trait CreditsSendsToOrderTrait
{
    /**
     * @param array<int|string, mixed> $conditions which of those sends the order may be credited to
     */
    private function creditSends(
        string $table,
        int $customerId,
        int $orderId,
        int $lookbackDays,
        array $conditions
    ): void {
        $this->resourceConnection->getConnection()->update(
            $this->resourceConnection->getTableName($table),
            ['acted_at' => date('Y-m-d H:i:s'), 'order_id' => $orderId],
            array_merge([
                'customer_id = ?' => $customerId,
                'acted_at IS NULL',
                'sent_at >= ?' => date('Y-m-d H:i:s', (int) strtotime("-{$lookbackDays} days")),
            ], $conditions)
        );
    }

    /**
     * SQL condition: the send was made before the order was placed. Orders are saved again long
     * after they were placed (invoiced, shipped, commented on), so "being saved now" says nothing.
     */
    private function sentBeforeOrder(int $orderId): string
    {
        $placedAt = $this->resourceConnection->getConnection()->select()
            ->from($this->resourceConnection->getTableName('sales_order'), ['created_at'])
            ->where('entity_id = ?', $orderId);

        return sprintf('sent_at <= (%s)', $placedAt);
    }
}
