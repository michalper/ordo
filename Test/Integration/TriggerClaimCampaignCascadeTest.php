<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Ordo\Automation\Cron\PruneAnniversaryTriggerClaims;
use PHPUnit\Framework\TestCase;

/**
 * Real database: deleting a campaign deletes its inactive, anniversary and segment blast claims,
 * and the anniversary prune drops claims from before last year only.
 *
 * Run from the Magento root: vendor/bin/phpunit --bootstrap app/bootstrap.php
 * vendor/michalper/ordo/Test/Integration/TriggerClaimCampaignCascadeTest.php
 */
class TriggerClaimCampaignCascadeTest extends TestCase
{
    private const int CUSTOMER_ID = 987654322;
    private const array TABLES = [
        'ordo_customer_inactive_trigger_claim',
        'ordo_customer_anniversary_trigger_claim',
        'ordo_segment_blast_trigger_claim',
    ];

    public function testDeletingACampaignDeletesItsClaimsAndThePruneKeepsRecentYears(): void
    {
        require_once BP . '/app/bootstrap.php';
        $objectManager = Bootstrap::create(BP, $_SERVER)->getObjectManager();
        $resource = $objectManager->get(ResourceConnection::class);
        $connection = $resource->getConnection();
        $campaignTable = $resource->getTableName('ordo_campaign');
        $anniversaryTable = $resource->getTableName('ordo_customer_anniversary_trigger_claim');
        $year = (int) date('Y');

        $campaignIds = [];
        try {
            foreach (['deleted', 'kept'] as $name) {
                $connection->insert($campaignTable, ['name' => 'Claim cascade test ' . $name, 'enabled' => 0]);
                $campaignIds[$name] = (int) $connection->lastInsertId($campaignTable);
            }
            foreach (self::TABLES as $table) {
                $row = ['customer_id' => self::CUSTOMER_ID, 'campaign_id' => $campaignIds['deleted']];
                if ($table === 'ordo_customer_anniversary_trigger_claim') {
                    $row['fired_year'] = $year;
                }
                $connection->insert($resource->getTableName($table), $row);
            }
            foreach ([$year - 2, $year - 1, $year] as $firedYear) {
                $connection->insert($anniversaryTable, [
                    'customer_id' => self::CUSTOMER_ID,
                    'campaign_id' => $campaignIds['kept'],
                    'fired_year' => $firedYear,
                ]);
            }

            $connection->delete($campaignTable, ['entity_id = ?' => $campaignIds['deleted']]);
            unset($campaignIds['deleted']);
            foreach (self::TABLES as $table) {
                self::assertSame('0', (string) $connection->fetchOne(
                    $connection->select()->from($resource->getTableName($table), 'COUNT(*)')
                        ->where('customer_id = ?', self::CUSTOMER_ID)
                        ->where('campaign_id <> ?', $campaignIds['kept'])
                ), $table);
            }

            $objectManager->create(PruneAnniversaryTriggerClaims::class)->execute();

            $years = array_map('intval', $connection->fetchCol(
                $connection->select()->from($anniversaryTable, 'fired_year')
                    ->where('customer_id = ?', self::CUSTOMER_ID)->order('fired_year')
            ));
            self::assertSame([$year - 1, $year], $years);
        } finally {
            foreach ($campaignIds as $id) {
                $connection->delete($campaignTable, ['entity_id = ?' => $id]);
            }
        }
    }
}
