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
}
