<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Ordo\Automation\Cron\PruneScheduledCampaignActions;
use PHPUnit\Framework\TestCase;

/**
 * The prune deletes delayed campaign steps that ran more than 90 days ago (the default) and keeps
 * steps that ran recently and every step still waiting, however old its run_at is.
 *
 * Run from the Magento root: vendor/bin/phpunit --bootstrap app/bootstrap.php
 * vendor/michalper/ordo/Test/Integration/PruneScheduledCampaignActionsTest.php
 */
class PruneScheduledCampaignActionsTest extends TestCase
{
    public function testDeletesOnlyStepsThatRanBeforeTheRetention(): void
    {
        require_once BP . '/app/bootstrap.php';
        $objectManager = Bootstrap::create(BP, $_SERVER)->getObjectManager();
        $resource = $objectManager->get(ResourceConnection::class);
        $connection = $resource->getConnection();
        $campaignTable = $resource->getTableName('ordo_campaign');
        $actionTable = $resource->getTableName('ordo_campaign_action');
        $scheduledTable = $resource->getTableName('ordo_campaign_scheduled_action');

        $connection->insert($campaignTable, ['name' => 'Prune scheduled actions integration test', 'enabled' => 0]);
        $campaignId = (int) $connection->lastInsertId($campaignTable);
        $connection->insert($actionTable, ['campaign_id' => $campaignId, 'type' => 'add_tag']);
        $actionId = (int) $connection->lastInsertId($actionTable);

        $daysAgo = static fn (int $days): string => date('Y-m-d H:i:s', strtotime("-{$days} days"));
        $insert = static function (string $runAt, ?string $executedAt) use ($connection, $scheduledTable, $campaignId, $actionId): int {
            $connection->insert($scheduledTable, [
                'campaign_id' => $campaignId,
                'resume_action_id' => $actionId,
                'customer_id' => 1,
                'context' => '{}',
                'run_at' => $runAt,
                'executed_at' => $executedAt,
            ]);

            return (int) $connection->lastInsertId($scheduledTable);
        };

        try {
            $ranLongAgo = $insert($daysAgo(101), $daysAgo(100));
            $ranRecently = $insert($daysAgo(11), $daysAgo(10));
            $stillWaiting = $insert($daysAgo(200), null);

            $objectManager->create(PruneScheduledCampaignActions::class)->execute();

            $left = array_map('intval', $connection->fetchCol(
                $connection->select()->from($scheduledTable, ['entity_id'])->where('campaign_id = ?', $campaignId)
            ));
            sort($left);
            self::assertSame([$ranRecently, $stillWaiting], $left);
            self::assertNotContains($ranLongAgo, $left);
        } finally {
            // Deleting the campaign cascades to its actions and scheduled actions.
            $connection->delete($campaignTable, ['entity_id = ?' => $campaignId]);
        }
    }
}
