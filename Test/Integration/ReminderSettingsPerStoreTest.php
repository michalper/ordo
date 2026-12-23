<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Ordo\Automation\Cron\ExpireOverdueOffers;
use Ordo\Automation\Cron\SendOfferExpiryReminders;
use Ordo\Automation\Cron\SendReorderReminders;
use Ordo\Automation\Cron\TagInactiveCustomers;
use Ordo\Automation\Model\CustomerTagManager;
use PHPUnit\Framework\TestCase;

/**
 * Run from the Magento root: vendor/bin/phpunit --bootstrap app/bootstrap.php
 * vendor/michalper/ordo/Test/Integration/ReminderSettingsPerStoreTest.php
 */
class ReminderSettingsPerStoreTest extends TestCase
{
    use MakesStoreScopedCronTrait;

    public function testReorderReminders(): void
    {
        foreach ([$this->customerId, $this->otherCustomerId] as $customerId) {
            $this->insert('ordo_reorder_cycle', [
                'customer_id' => $customerId,
                'sku' => 'ordo-store-settings',
                'avg_interval_days' => 30,
                'last_order_date' => date('Y-m-d', time() - 30 * 86400),
                'next_expected_date' => date('Y-m-d'),
                'orders_considered' => 3,
            ]);
        }

        $this->runStoreScopedCron(SendReorderReminders::class, 'isReorderReminderEnabled', ['getReorderLeadDays' => 1]);

        $this->assertOnlyTheFirstCustomerWasReached();
    }

    public function testOfferRemindersAndExpiry(): void
    {
        $offerIds = [];
        foreach ([$this->customerId, $this->otherCustomerId] as $customerId) {
            $offerIds[$customerId] = $this->insert('ordo_offer', [
                'customer_id' => $customerId,
                'reference' => uniqid('ordo-'),
                'status' => 'sent',
                'expires_at' => date('Y-m-d', time() + 86400),
            ]);
        }

        $this->runStoreScopedCron(SendOfferExpiryReminders::class, 'isOfferReminderEnabled', ['getOfferLeadDays' => 2]);
        $this->assertOnlyTheFirstCustomerWasReached();

        $offerTable = $this->resource->getTableName('ordo_offer');
        $this->connection->update(
            $offerTable,
            ['expires_at' => date('Y-m-d', time() - 86400)],
            ['entity_id IN (?)' => $offerIds]
        );
        $this->runStoreScopedCron(ExpireOverdueOffers::class, 'isOfferReminderEnabled');

        $statuses = $this->connection->fetchPairs(
            $this->connection->select()
                ->from($offerTable, ['customer_id', 'status'])
                ->where('entity_id IN (?)', $offerIds)
        );
        self::assertSame('expired', $statuses[$this->customerId]);
        self::assertSame('sent', $statuses[$this->otherCustomerId]);
    }

    public function testInactiveTagIsNeitherAddedNorTakenAwayWhereItIsOff(): void
    {
        $tagManager = self::$objectManager->get(CustomerTagManager::class);
        $taggedEarlier = $this->createCustomer(0);
        $tagManager->addTag($taggedEarlier, TagInactiveCustomers::TAG_INACTIVE);
        $this->connection->update(
            $this->resource->getTableName('customer_entity'),
            ['created_at' => date('Y-m-d H:i:s')],
            ['entity_id = ?' => $taggedEarlier]
        );

        $this->runStoreScopedCron(
            TagInactiveCustomers::class,
            'isLifecycleEmailsEnabled',
            ['getWinBackInactiveDays' => 9000]
        );

        self::assertTrue($tagManager->hasTag($this->customerId, TagInactiveCustomers::TAG_INACTIVE));
        self::assertFalse($tagManager->hasTag($this->otherCustomerId, TagInactiveCustomers::TAG_INACTIVE));
        self::assertTrue($tagManager->hasTag($taggedEarlier, TagInactiveCustomers::TAG_INACTIVE));
    }
}
