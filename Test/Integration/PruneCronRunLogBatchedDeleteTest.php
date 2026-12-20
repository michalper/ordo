<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Ordo\Automation\Cron\PruneCronRunLog;
use PHPUnit\Framework\TestCase;

/**
 * The prune crons delete through Model\Cron\BatchedRowDeleter, 1,000 rows per statement. This
 * runs a real prune over more than two batches of expired rows on the real table and checks
 * every expired row is gone while a recent one stays.
 *
 * Run from the Magento root: vendor/bin/phpunit --bootstrap app/bootstrap.php
 * vendor/michalper/ordo/Test/Integration/PruneCronRunLogBatchedDeleteTest.php
 */
class PruneCronRunLogBatchedDeleteTest extends TestCase
{
    private const string MARKER = 'batched-prune-integration-test';

    public function testDeletesEveryExpiredRowAcrossSeveralBatchesAndKeepsRecentOnes(): void
    {
        require_once BP . '/app/bootstrap.php';
        $objectManager = Bootstrap::create(BP, $_SERVER)->getObjectManager();
        $resource = $objectManager->get(ResourceConnection::class);
        $connection = $resource->getConnection();
        $table = $resource->getTableName('ordo_cron_run_log');

        $old = date('Y-m-d H:i:s', strtotime('-40 days'));
        $rows = [];
        for ($i = 0; $i < 2500; $i++) {
            $rows[] = ['level' => 'summary', 'message' => self::MARKER, 'created_at' => $old];
        }
        $connection->insertMultiple($table, $rows);
        $connection->insert($table, ['level' => 'summary', 'message' => self::MARKER . '-recent']);

        try {
            $objectManager->create(PruneCronRunLog::class)->execute();

            $countByMessage = static fn (string $message): int => (int) $connection->fetchOne(
                $connection->select()->from($table, ['COUNT(*)'])->where('message = ?', $message)
            );
            self::assertSame(0, $countByMessage(self::MARKER));
            self::assertSame(1, $countByMessage(self::MARKER . '-recent'));
        } finally {
            $connection->delete($table, ['message LIKE ?' => self::MARKER . '%']);
        }
    }
}
