<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Ordo\Automation\Cron\DispatchCustomerAnniversaryCampaigns;
use Ordo\Automation\Cron\DispatchCustomerInactiveCampaigns;
use Ordo\Automation\Cron\ScanBackInStockAlerts;
use PHPUnit\Framework\TestCase;

/**
 * Run from the Magento root: vendor/bin/phpunit --bootstrap app/bootstrap.php
 * vendor/michalper/ordo/Test/Integration/TriggerSettingsPerStoreTest.php
 */
class TriggerSettingsPerStoreTest extends TestCase
{
    use MakesStoreScopedCronTrait;

    public function testAnniversaryTrigger(): void
    {
        $this->createCampaign('customer_anniversary', ['date_source' => 'dob']);

        $this->runStoreScopedCron(
            DispatchCustomerAnniversaryCampaigns::class,
            'isCustomerAnniversaryTriggerEnabled'
        );

        $this->assertOnlyTheFirstCustomerWasReached();
    }

    public function testInactiveTrigger(): void
    {
        $this->createCampaign('customer_inactive', ['days' => 9000]);

        $this->runStoreScopedCron(
            DispatchCustomerInactiveCampaigns::class,
            'isCustomerInactiveTriggerEnabled',
            ['getCustomerInactiveRefireCooldownDays' => 30]
        );

        $this->assertOnlyTheFirstCustomerWasReached();
    }

    public function testPriceWatchReadsGuestsAndCustomersOfTheStore(): void
    {
        $productId = $this->insert('catalog_product_entity', [
            'attribute_set_id' => 4,
            'type_id' => 'simple',
            'sku' => uniqid('ordo-store-'),
        ]);
        $watches = [];
        foreach ([$this->customerId, $this->otherCustomerId, null] as $customerId) {
            $watches[] = $this->insert('ordo_price_watch_subscription', [
                'customer_id' => $customerId,
                'guest_email' => $customerId === null ? 'guest@example.com' : null,
                'product_id' => $productId,
                'watch_type' => 'back_in_stock',
            ]);
        }

        $this->runStoreScopedCron(
            ScanBackInStockAlerts::class,
            'isPriceWatchEnabled',
            ['getPriceWatchScanBatchSize' => 500]
        );

        $scanned = $this->connection->fetchCol(
            $this->connection->select()
                ->from($this->resource->getTableName('ordo_price_watch_subscription'), ['entity_id'])
                ->where('entity_id IN (?)', $watches)
                ->where('last_scanned_at IS NOT NULL')
                ->order('entity_id')
        );
        self::assertEquals([$watches[0], $watches[2]], $scanned);
    }

    /**
     * @param array<string, int|string> $params
     */
    private function createCampaign(string $trigger, array $params): void
    {
        $this->insert('ordo_campaign_trigger', [
            'campaign_id' => $this->insert('ordo_campaign', ['name' => 'Store settings', 'enabled' => 1]),
            'trigger_event' => $trigger,
            'params' => json_encode($params),
        ]);
    }
}
