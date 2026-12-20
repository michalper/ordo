<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Ordo\Automation\Cron\PruneVisitorTags;
use PHPUnit\Framework\TestCase;

/**
 * Real database, default 90 days: a visitor tag added 100 days ago is deleted, one added 10 days
 * ago stays.
 *
 * Run from the Magento root: vendor/bin/phpunit --bootstrap app/bootstrap.php
 * vendor/michalper/ordo/Test/Integration/PruneVisitorTagsTest.php
 */
class PruneVisitorTagsTest extends TestCase
{
    public function testDeletesOnlyTagsAddedBeforeTheRetention(): void
    {
        require_once BP . '/app/bootstrap.php';
        $objectManager = Bootstrap::create(BP, $_SERVER)->getObjectManager();
        $resource = $objectManager->get(ResourceConnection::class);
        $connection = $resource->getConnection();
        $table = $resource->getTableName('ordo_visitor_tag');
        $visitorId = 'ordo-prune-test-' . uniqid();

        try {
            $connection->insert($table, [
                'visitor_id' => $visitorId,
                'tag' => 'old',
                'added_at' => date('Y-m-d H:i:s', strtotime('-100 days')),
            ]);
            $connection->insert($table, [
                'visitor_id' => $visitorId,
                'tag' => 'recent',
                'added_at' => date('Y-m-d H:i:s', strtotime('-10 days')),
            ]);

            $objectManager->create(PruneVisitorTags::class)->execute();

            self::assertSame(['recent'], $connection->fetchCol(
                $connection->select()->from($table, ['tag'])->where('visitor_id = ?', $visitorId)
            ));
        } finally {
            $connection->delete($table, ['visitor_id = ?' => $visitorId]);
        }
    }
}
