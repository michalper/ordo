<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Ordo\Automation\Cron\SendBrowseAbandonmentReminders;
use Ordo\Automation\Cron\SendStalledPaymentReminders;
use Ordo\Automation\Cron\SendWishlistAbandonmentReminders;
use PHPUnit\Framework\TestCase;

/**
 * Run from the Magento root: vendor/bin/phpunit --bootstrap app/bootstrap.php
 * vendor/michalper/ordo/Test/Integration/AbandonmentSettingsPerStoreTest.php
 */
class AbandonmentSettingsPerStoreTest extends TestCase
{
    use MakesStoreScopedCronTrait;

    public function testBrowseAbandonment(): void
    {
        foreach ([$this->customerId, $this->otherCustomerId] as $customerId) {
            $this->insert('ordo_visitor_event', [
                'visitor_id' => uniqid('ordo-'),
                'customer_id' => $customerId,
                'event_type' => 'product_view',
                'event_key' => 'ordo-store-settings',
                'created_at' => date('Y-m-d H:i:s', time() - 7200),
            ]);
        }

        $this->runStoreScopedCron(SendBrowseAbandonmentReminders::class, 'isBrowseAbandonmentEnabled', [
            'getBrowseAbandonmentDelayMinutes' => 60,
            'getBrowseAbandonmentMaxReminders' => 1,
        ]);

        $this->assertOnlyTheFirstCustomerWasReached();
    }

    public function testWishlistAbandonment(): void
    {
        $productId = $this->insert('catalog_product_entity', [
            'attribute_set_id' => 4,
            'type_id' => 'simple',
            'sku' => uniqid('ordo-store-'),
        ]);
        foreach ([$this->customerId, $this->otherCustomerId] as $customerId) {
            $this->insert('wishlist_item', [
                'wishlist_id' => $this->insert('wishlist', [
                    'customer_id' => $customerId,
                    'sharing_code' => bin2hex(random_bytes(16)),
                ]),
                'product_id' => $productId,
                'store_id' => $this->storeId,
                'qty' => 1,
                'added_at' => date('Y-m-d H:i:s', time() - 8 * 86400),
            ]);
        }

        $this->runStoreScopedCron(SendWishlistAbandonmentReminders::class, 'isWishlistAbandonmentEnabled', [
            'getWishlistAbandonmentDelayDays' => 7,
            'getWishlistAbandonmentMaxReminders' => 1,
            'getWishlistAbandonmentMaxAgeDays' => 2,
        ]);

        $this->assertOnlyTheFirstCustomerWasReached();
    }

    public function testStalledPaymentFollowsTheStoreOfTheOrder(): void
    {
        foreach ([$this->customerId => $this->storeId, $this->otherCustomerId => 0] as $customerId => $storeId) {
            $this->insert('sales_order', [
                'increment_id' => uniqid('ordo-'),
                'customer_id' => $customerId,
                'store_id' => $storeId,
                'state' => 'pending_payment',
                'status' => 'pending_payment',
                'created_at' => date('Y-m-d H:i:s', time() - 5 * 3600),
            ]);
        }

        $this->runStoreScopedCron(SendStalledPaymentReminders::class, 'isStalledPaymentReminderEnabled', [
            'getStalledPaymentLeadHours' => 4,
            'getStalledPaymentMaxAgeDays' => 1,
        ]);

        $this->assertOnlyTheFirstCustomerWasReached();
    }
}
