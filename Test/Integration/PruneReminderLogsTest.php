<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Ordo\Automation\Cron\PruneReminderLogs;
use PHPUnit\Framework\TestCase;

/**
 * Real database, default settings (90 days): an old credit limit alert row goes, a recent one
 * stays; an old unpaid-order reminder goes only once its order has left pending payment.
 *
 * Run from the Magento root: vendor/bin/phpunit --bootstrap app/bootstrap.php
 * vendor/michalper/ordo/Test/Integration/PruneReminderLogsTest.php
 */
class PruneReminderLogsTest extends TestCase
{
    private const int CUSTOMER_ID = 987654321;

    public function testDeletesOldRowsButKeepsTheReminderOfAnOrderStillAwaitingPayment(): void
    {
        require_once BP . '/app/bootstrap.php';
        $objectManager = Bootstrap::create(BP, $_SERVER)->getObjectManager();
        $resource = $objectManager->get(ResourceConnection::class);
        $connection = $resource->getConnection();
        $alertTable = $resource->getTableName('ordo_credit_limit_alert_log');
        $stalledTable = $resource->getTableName('ordo_stalled_payment_reminder_log');
        $orderTable = $resource->getTableName('sales_order');
        $old = date('Y-m-d H:i:s', strtotime('-120 days'));
        $recent = date('Y-m-d H:i:s', strtotime('-10 days'));

        $connection->insert($orderTable, [
            'state' => 'pending_payment',
            'status' => 'pending_payment',
            'increment_id' => 'ORDO-PRUNE-TEST-' . uniqid(),
        ]);
        $pendingOrderId = (int) $connection->lastInsertId($orderTable);
        $goneOrderId = $pendingOrderId + 1_000_000;

        try {
            foreach ([$old, $recent] as $sentAt) {
                $connection->insert($alertTable, [
                    'customer_id' => self::CUSTOMER_ID,
                    'threshold_percent' => 80,
                    'utilization_percent' => 85,
                    'sent_at' => $sentAt,
                ]);
            }
            foreach ([$pendingOrderId, $goneOrderId] as $orderId) {
                $connection->insert($stalledTable, [
                    'order_id' => $orderId,
                    'customer_id' => self::CUSTOMER_ID,
                    'sent_at' => $old,
                ]);
            }

            $objectManager->create(PruneReminderLogs::class)->execute();

            self::assertSame([$recent], $connection->fetchCol(
                $connection->select()->from($alertTable, ['sent_at'])->where('customer_id = ?', self::CUSTOMER_ID)
            ));
            self::assertSame([(string) $pendingOrderId], $connection->fetchCol(
                $connection->select()->from($stalledTable, ['order_id'])->where('customer_id = ?', self::CUSTOMER_ID)
            ));
        } finally {
            $connection->delete($alertTable, ['customer_id = ?' => self::CUSTOMER_ID]);
            $connection->delete($stalledTable, ['customer_id = ?' => self::CUSTOMER_ID]);
            $connection->delete($orderTable, ['entity_id = ?' => $pendingOrderId]);
        }
    }

    /**
     * A customer who stopped buying stays due for a reorder reminder every day; the old reminder
     * row is what stops a repeat, so it must survive the prune. A reminder from before the
     * customer's latest order no longer stops anything and goes.
     */
    public function testKeepsAnOldReorderReminderThatStillStopsARepeatSend(): void
    {
        require_once BP . '/app/bootstrap.php';
        $objectManager = Bootstrap::create(BP, $_SERVER)->getObjectManager();
        $resource = $objectManager->get(ResourceConnection::class);
        $connection = $resource->getConnection();
        $cycleTable = $resource->getTableName('ordo_reorder_cycle');
        $logTable = $resource->getTableName('ordo_reorder_reminder_log');
        $sentAt = date('Y-m-d H:i:s', strtotime('-160 days'));

        $cycleIds = [];
        try {
            // Lapsed: last order before the reminder, never reordered since.
            // Reordered: the customer ordered again after the reminder.
            foreach (['lapsed' => '-200 days', 'reordered' => '-30 days'] as $sku => $lastOrder) {
                $connection->insert($cycleTable, [
                    'customer_id' => self::CUSTOMER_ID,
                    'sku' => 'ORDO-PRUNE-TEST-' . $sku,
                    'avg_interval_days' => 30,
                    'last_order_date' => date('Y-m-d', strtotime($lastOrder)),
                    'next_expected_date' => date('Y-m-d', strtotime($lastOrder . ' +30 days')),
                    'orders_considered' => 3,
                ]);
                $cycleIds[$sku] = (int) $connection->lastInsertId($cycleTable);
                $connection->insert($logTable, ['reorder_cycle_id' => $cycleIds[$sku], 'sent_at' => $sentAt]);
            }

            $objectManager->create(PruneReminderLogs::class)->execute();

            self::assertSame([(string) $cycleIds['lapsed']], $connection->fetchCol(
                $connection->select()->from($logTable, ['reorder_cycle_id'])
                    ->where('reorder_cycle_id IN (?)', array_values($cycleIds))
            ));
        } finally {
            if ($cycleIds !== []) {
                $connection->delete($logTable, ['reorder_cycle_id IN (?)' => array_values($cycleIds)]);
                $connection->delete($cycleTable, ['entity_id IN (?)' => array_values($cycleIds)]);
            }
        }
    }
}
