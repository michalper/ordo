<?php
declare(strict_types=1);

namespace Ordo\Automation\Model;

/**
 * The orders and revenue an outcome log is credited with, for CampaignOutcomeLogger and
 * TriggerOutcomeLogger. The using class needs a `resourceConnection` property.
 *
 * One order can be on several rows: CreditsSendsToOrderTrait marks every open send of the customer.
 * Summing order totals over the rows counted a customer's single order once per message they had got.
 * So the distinct orders of each group come first, then the orders are read, without canceled ones.
 */
trait CountsCreditedOrdersTrait
{
    /**
     * @param string[] $groupBy columns of the log; the same order counts once in each group, and
     *     once overall when there are none
     * @param array<string, int|string> $conditions which log rows count
     * @return array<string, array{orders: int, revenue: float}> keyed by the group's column values
     *     joined with "|" ("" when there is no grouping); a group without orders is absent
     */
    private function creditedOrders(string $table, array $groupBy, array $conditions): array
    {
        $connection = $this->resourceConnection->getConnection();
        $credited = $connection->select()
            ->distinct()
            ->from($this->resourceConnection->getTableName($table), [...$groupBy, 'order_id'])
            ->where('order_id IS NOT NULL');
        foreach ($conditions as $condition => $value) {
            $credited->where($condition, $value);
        }

        $select = $connection->select()
            ->from(['credited' => $credited], $groupBy)
            ->joinInner(
                ['so' => $this->resourceConnection->getTableName('sales_order')],
                'so.entity_id = credited.order_id',
                ['orders' => 'COUNT(*)', 'revenue' => 'SUM(so.base_grand_total)']
            )
            ->where('so.state IS NULL OR so.state != ?', 'canceled');
        if ($groupBy !== []) {
            $select->group($groupBy);
        }

        /** @var array<int, array<string, string|int|null>> $rows */
        $rows = $connection->fetchAll($select);

        $totals = [];
        foreach ($rows as $row) {
            $key = implode('|', array_map(static fn (string $column): string => (string) $row[$column], $groupBy));
            $totals[$key] = ['orders' => (int) $row['orders'], 'revenue' => (float) $row['revenue']];
        }

        return $totals;
    }
}
