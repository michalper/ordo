<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Ordo\Automation\Cron\PruneTriggerOutcomeLog;
use Ordo\Automation\Model\TriggerOutcomeLogger;
use PHPUnit\Framework\TestCase;

/**
 * Real database, default 365 days: an old reminder without an order is deleted, an old one with an
 * order and a recent one stay, and the dashboard statistics are the same before and after.
 *
 * Run from the Magento root: vendor/bin/phpunit --bootstrap app/bootstrap.php
 * vendor/michalper/ordo/Test/Integration/PruneTriggerOutcomeLogTest.php
 */
class PruneTriggerOutcomeLogTest extends TestCase
{
    public function testDeletesOldSendsWithoutAnOrderAndKeepsTheStatistics(): void
    {
        require_once BP . '/app/bootstrap.php';
        $objectManager = Bootstrap::create(BP, $_SERVER)->getObjectManager();
        $resource = $objectManager->get(ResourceConnection::class);
        $connection = $resource->getConnection();
        $table = $resource->getTableName('ordo_trigger_outcome_log');
        $customerId = random_int(4_000_000_000, 4_200_000_000);

        // Rolled back at the end: the cron also prunes rows this test didn't create.
        $connection->beginTransaction();
        try {
            foreach ([[-400, null], [-400, -399], [-10, null]] as [$sentDaysAgo, $actedDaysAgo]) {
                $connection->insert($table, [
                    'trigger_type' => TriggerOutcomeLogger::TRIGGER_WIN_BACK,
                    'customer_id' => $customerId,
                    'sent_at' => date('Y-m-d H:i:s', (int) strtotime("{$sentDaysAgo} days")),
                    'acted_at' => $actedDaysAgo === null
                        ? null
                        : date('Y-m-d H:i:s', (int) strtotime("{$actedDaysAgo} days")),
                ]);
            }
            $logger = $objectManager->get(TriggerOutcomeLogger::class);
            $before = $logger->getStats();

            $objectManager->create(PruneTriggerOutcomeLog::class)->execute();

            self::assertSame($before, $logger->getStats());
            $left = $connection->fetchAll(
                $connection->select()->from($table, ['sent_at', 'acted_at'])->where('customer_id = ?', $customerId)
            );
            self::assertCount(2, $left);
            foreach ($left as $row) {
                self::assertTrue($row['acted_at'] !== null || strtotime($row['sent_at']) > strtotime('-11 days'));
            }
        } finally {
            $connection->rollBack();
        }
    }
}
