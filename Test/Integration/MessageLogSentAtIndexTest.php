<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use PHPUnit\Framework\TestCase;

/**
 * PruneMessageLog deletes ordo_message_log rows by sent_at alone. Without an index whose first
 * column is sent_at, that daily delete is a full scan of the module's fastest-growing table.
 *
 * Run from the Magento root: vendor/bin/phpunit --bootstrap app/bootstrap.php
 * vendor/michalper/ordo/Test/Integration/MessageLogSentAtIndexTest.php
 */
class MessageLogSentAtIndexTest extends TestCase
{
    public function testThePruneDeleteCanUseAnIndexOnSentAt(): void
    {
        require_once BP . '/app/bootstrap.php';
        $objectManager = Bootstrap::create(BP, $_SERVER)->getObjectManager();
        $resource = $objectManager->get(ResourceConnection::class);
        $connection = $resource->getConnection();
        $table = $resource->getTableName('ordo_message_log');

        $plan = $connection->fetchRow(
            'EXPLAIN DELETE FROM ' . $connection->quoteIdentifier($table) . ' WHERE sent_at < ?',
            ['2000-01-01 00:00:00']
        );

        self::assertContains(
            'ORDO_MESSAGE_LOG_SENT_AT',
            explode(',', (string) ($plan['possible_keys'] ?? '')),
            'The prune delete must be able to use the sent_at index, not scan the whole table.'
        );
    }
}
