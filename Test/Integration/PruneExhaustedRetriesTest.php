<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Ordo\Automation\Cron\PruneExhaustedRetries;
use PHPUnit\Framework\TestCase;

/**
 * Real database, default 90 days: an exhausted message send retry last touched 100 days ago is
 * deleted; an exhausted one from 10 days ago and one still being retried (old, but attempts below
 * the max) stay.
 *
 * Run from the Magento root: vendor/bin/phpunit --bootstrap app/bootstrap.php
 * vendor/michalper/ordo/Test/Integration/PruneExhaustedRetriesTest.php
 */
class PruneExhaustedRetriesTest extends TestCase
{
    private const string ACTION_TYPE = 'ordo_prune_retry_test';

    public function testDeletesOnlyExhaustedRowsPastTheRetention(): void
    {
        require_once BP . '/app/bootstrap.php';
        $objectManager = Bootstrap::create(BP, $_SERVER)->getObjectManager();
        $resource = $objectManager->get(ResourceConnection::class);
        $connection = $resource->getConnection();
        $table = $resource->getTableName('ordo_message_send_retry');
        $daysAgo = static fn (int $days): string => date('Y-m-d H:i:s', strtotime("-{$days} days"));

        try {
            $ids = [];
            foreach (['exhaustedOld' => [5, 100], 'exhaustedRecent' => [5, 10], 'stillRetrying' => [2, 100]] as $key => [$attempts, $days]) {
                $connection->insert($table, [
                    'action_type' => self::ACTION_TYPE,
                    'context' => '{}',
                    'params' => '{}',
                    'attempts' => $attempts,
                    'next_retry_at' => $daysAgo($days),
                ]);
                $ids[$key] = (string) $connection->lastInsertId($table);
            }

            $objectManager->create(PruneExhaustedRetries::class)->execute();

            $left = $connection->fetchCol(
                $connection->select()->from($table, ['entity_id'])->where('action_type = ?', self::ACTION_TYPE)
                    ->order('entity_id')
            );
            self::assertSame([$ids['exhaustedRecent'], $ids['stillRetrying']], $left);
        } finally {
            $connection->delete($table, ['action_type = ?' => self::ACTION_TYPE]);
        }
    }
}
