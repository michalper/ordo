<?php
declare(strict_types=1);

namespace Ordo\Automation\Cron;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;
use Ordo\Automation\Api\Data\CampaignTriggerInterface;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\CampaignDispatcher;
use Ordo\Automation\Model\Cron\CronRunLogger;
use Ordo\Automation\Model\Cron\CustomerStoreFilter;
use Ordo\Automation\Model\Cron\ReminderLogStore;
use Ordo\Automation\Model\Cron\RunTimeBudget;
use Ordo\Automation\Model\Cron\StoreSettingGroups;

/**
 * The wishlist-funnel counterpart to Cron\SendBrowseAbandonmentReminders, same "claim before
 * dispatch, no built-in action" shape - finds registered customers who added a product to their
 * wishlist (Magento core's own native `wishlist`/`wishlist_item` tables, NOT this module's
 * `ordo_visitor_event` - a Magento wishlist always requires a logged-in customer, so there's no
 * anonymous-visitor carve-out to make here, same reasoning Observer\TrackWishlistAdd's own
 * docblock gives) at least `delay_days` ago and have placed no non-canceled order line for that
 * exact SKU since the item was added, then dispatches a `wishlist_abandoned` campaign trigger for
 * them - capped per customer/product the same way browse_abandoned caps reminders, via a
 * dedicated log table.
 *
 * Unlike SendBrowseAbandonmentReminders' "placed no order at all since the view" check (loose,
 * because a single product view isn't a strong enough purchase intent signal to tie the
 * "did they buy" check to that exact SKU), a wishlist add is a much stronger, deliberate signal -
 * so this scopes the "did they already buy" check to the exact SKU, not "any order since", the
 * same per-SKU join shape Model\Purchase\PurchasedProductResolver::hasPurchasedSku() already
 * established for the `purchased_sku` condition (sales_order joined to sales_order_item on
 * oi.sku), with an added date bound (order placed after the wishlist add, not merely ever) since
 * a customer who already owned the SKU before wishlisting it again isn't "abandoning" anything.
 *
 * Deliberately dispatches a campaign trigger only, with no built-in reminder email of its own,
 * same reasoning as browse_abandoned - a store wires whatever action it wants onto the
 * `wishlist_abandoned` trigger via the campaign builder.
 *
 * The shared scan/claim/dispatch mechanics (crash-safe claim-before-dispatch, the concurrent-run
 * freshness guard, logging) live in AbstractCappedTriggerDispatchCron - this class only supplies
 * the SELECT and the trigger code.
 *
 * @phpstan-type WishlistAbandonedRow array{
 *     customer_id: int|string,
 *     event_key: string,
 *     reminders_sent: int|string,
 *     last_event_at: string
 * }
 */
class SendWishlistAbandonmentReminders extends AbstractCappedTriggerDispatchCron
{
    private const string LOG_TABLE = 'ordo_wishlist_abandoned_reminder_log';

    public function __construct(
        private readonly Config $config,
        ResourceConnection $resourceConnection,
        CampaignDispatcher $campaignDispatcher,
        CronRunLogger $cronRunLogger,
        ReminderLogStore $reminderLogStore,
        RunTimeBudget $runTimeBudget,
        private readonly StoreSettingGroups $storeSettingGroups,
        private readonly CustomerStoreFilter $customerStoreFilter
    ) {
        parent::__construct(
            $resourceConnection,
            $campaignDispatcher,
            $cronRunLogger,
            $reminderLogStore,
            $runTimeBudget
        );
    }

    protected function isEnabled(): bool
    {
        return $this->settingGroups() !== [];
    }

    protected function logTable(): string
    {
        return self::LOG_TABLE;
    }

    protected function triggerCode(): string
    {
        return CampaignTriggerInterface::TRIGGER_WISHLIST_ABANDONED;
    }

    protected function triggerLabel(): string
    {
        return 'wishlist abandonment';
    }

    /**
     * @return list<array{storeIds: list<int>|null, settings: array{delayDays: int, maxReminders: int, maxAgeDays: int}}>
     */
    private function settingGroups(): array
    {
        return $this->storeSettingGroups->group(
            fn (int $storeId): ?array => $this->config->isWishlistAbandonmentEnabled($storeId) ? [
                'delayDays' => $this->config->getWishlistAbandonmentDelayDays($storeId),
                'maxReminders' => $this->config->getWishlistAbandonmentMaxReminders($storeId),
                'maxAgeDays' => $this->config->getWishlistAbandonmentMaxAgeDays($storeId),
            ] : null
        );
    }

    /**
     * Rows of one customer always come from one group, so they stay newest first.
     *
     * @return array<int, WishlistAbandonedRow>
     */
    protected function fetchDueRows(): array
    {
        $rows = [];
        foreach ($this->settingGroups() as ['storeIds' => $storeIds, 'settings' => $settings]) {
            $rows[] = $this->fetchDueRowsForStores($storeIds, $settings);
        }

        return array_merge(...$rows);
    }

    /**
     * @param list<int>|null $storeIds
     * @param array{delayDays: int, maxReminders: int, maxAgeDays: int} $settings
     * @return array<int, WishlistAbandonedRow>
     */
    private function fetchDueRowsForStores(?array $storeIds, array $settings): array
    {
        $delayDays = $settings['delayDays'];
        $maxReminders = $settings['maxReminders'];
        $cutoff = date('Y-m-d H:i:s', (int) strtotime("-{$delayDays} days"));
        $maxAgeDays = $settings['maxAgeDays'];
        // 0 = no limit: the epoch keeps the condition in place but excludes nothing.
        $oldest = $maxAgeDays > 0
            ? date('Y-m-d H:i:s', (int) strtotime('-' . ($delayDays + $maxAgeDays) . ' days'))
            : '1970-01-01 00:00:00';

        $connection = $this->resourceConnection->getConnection();
        $wishlistTable = $this->resourceConnection->getTableName('wishlist');
        $wishlistItemTable = $this->resourceConnection->getTableName('wishlist_item');
        $productTable = $this->resourceConnection->getTableName('catalog_product_entity');
        $orderTable = $this->resourceConnection->getTableName('sales_order');
        $orderItemTable = $this->resourceConnection->getTableName('sales_order_item');
        $logTable = $this->resourceConnection->getTableName(self::LOG_TABLE);

        // 'canceled' is a fixed, trusted literal (Magento's own Order::STATE_CANCELED value), not
        // user-controlled input - embedded directly rather than through quote()/quoteInto(),
        // which exist to escape untrusted values, not to type-juggle a literal already known safe.
        // A configurable product's order line has the product's own id but the chosen variant's SKU.
        // The SKU still counts for orders imported without product ids.
        $notExistsOrderSince = sprintf(
            'NOT EXISTS (SELECT 1 FROM %s AS o INNER JOIN %s AS oi ON oi.order_id = o.entity_id'
                . " WHERE o.customer_id = w.customer_id AND o.state != 'canceled'"
                . ' AND (oi.product_id = wi.product_id OR oi.sku = cpe.sku) AND o.created_at > wi.added_at)',
            $connection->quoteIdentifier($orderTable),
            $connection->quoteIdentifier($orderItemTable)
        );

        $select = $connection->select()
            ->from(['wi' => $wishlistItemTable], ['last_event_at' => new \Zend_Db_Expr('MAX(wi.added_at)')])
            ->joinInner(['w' => $wishlistTable], 'w.wishlist_id = wi.wishlist_id', ['customer_id' => 'w.customer_id'])
            ->joinInner(['cpe' => $productTable], 'cpe.entity_id = wi.product_id', ['event_key' => 'cpe.sku'])
            ->joinLeft(
                ['l' => $logTable],
                'l.customer_id = w.customer_id AND l.event_key = cpe.sku',
                ['reminders_sent' => new \Zend_Db_Expr('COUNT(l.entity_id)')]
            )
            ->where('wi.added_at <= ?', $cutoff)
            ->where('wi.added_at >= ?', $oldest)
            ->where($notExistsOrderSince)
            ->group(['w.customer_id', 'cpe.sku'])
            ->having('reminders_sent < ?', $maxReminders)
            // A follow-up reminder waits the same delay after the previous one - the cutoff above
            // is measured from the cart/event itself, which a sent reminder never moves, so without
            // this every extra reminder went out at the very next cron tick.
            ->having('MAX(l.sent_at) IS NULL OR MAX(l.sent_at) <= ?', $cutoff)
            ->order('last_event_at DESC');

        /** @var Select $select order() is documented to return the parent class */
        $this->customerStoreFilter->apply($select, 'w.customer_id', $storeIds);

        /** @var array<int, WishlistAbandonedRow> $rows */
        $rows = $connection->fetchAll($select);

        return $rows;
    }
}
