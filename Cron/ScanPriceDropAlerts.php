<?php
declare(strict_types=1);

namespace Ordo\Automation\Cron;

use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\App\ResourceConnection;
use Ordo\Automation\Api\Data\CampaignTriggerInterface;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\CampaignDispatcher;
use Ordo\Automation\Model\Cron\CronRunLogger;
use Ordo\Automation\Model\Cron\CustomerStoreFilter;
use Ordo\Automation\Model\Cron\RunTimeBudget;
use Ordo\Automation\Model\Cron\StoreSettingGroups;
use Ordo\Automation\Model\PriceWatch\GuestPriceWatchNotifier;
use Ordo\Automation\Model\PriceWatch\PriceWatchSubscription;
use Ordo\Automation\Model\PriceWatch\WatchedPriceReader;

/**
 * Scans ordo_price_watch_subscription rows with watch_type `price_drop` and no notified_at yet
 * (see PriceWatchSubscriptionManager::register(), which clears notified_at whenever a watch is
 * (re-)armed), reads the price each watcher pays (WatchedPriceReader), and dispatches a `price_drop`
 * campaign trigger the first time the current price is genuinely lower than the row's own
 * last_known_price — a snapshot captured at registration time (or the last time this cron
 * updated it), not the product's original/list price, so a subscription only ever fires once per
 * real drop, never again on every scan while the price stays low.
 *
 * Batched via LIMIT (Helper\Config::getPriceWatchScanBatchSize()), same reasoning as every other
 * scan cron in this module: an unbounded table scan here would grow linearly with how many
 * watches exist, not with how many actually changed since the last run.
 *
 * Guest watches (no customer_id) still get their last_known_price refreshed every run; a guest never
 * dispatches a campaign trigger — every condition/action a campaign can run here assumes a real
 * customer_id, same restriction SendAbandonedCartReminders applies to guest quotes — but one that
 * gave an email at registration gets notified directly instead of through the campaign engine, see
 * AbstractPriceWatchScanCron/GuestPriceWatchNotifier.
 *
 * The shared scan/claim/dispatch mechanics (batching, crash-safe claim-before-dispatch, guest
 * exclusion, logging) live in AbstractPriceWatchScanCron — this class only supplies the
 * price-specific comparison.
 */
class ScanPriceDropAlerts extends AbstractPriceWatchScanCron
{
    public function __construct(
        Config $config,
        ResourceConnection $resourceConnection,
        ProductRepositoryInterface $productRepository,
        SearchCriteriaBuilder $searchCriteriaBuilder,
        CampaignDispatcher $campaignDispatcher,
        GuestPriceWatchNotifier $guestPriceWatchNotifier,
        CronRunLogger $cronRunLogger,
        RunTimeBudget $runTimeBudget,
        StoreSettingGroups $storeSettingGroups,
        CustomerStoreFilter $customerStoreFilter,
        private readonly WatchedPriceReader $watchedPriceReader
    ) {
        parent::__construct(
            $config,
            $resourceConnection,
            $productRepository,
            $searchCriteriaBuilder,
            $campaignDispatcher,
            $guestPriceWatchNotifier,
            $cronRunLogger,
            $runTimeBudget,
            $storeSettingGroups,
            $customerStoreFilter
        );
    }

    protected function watchType(): string
    {
        return PriceWatchSubscription::WATCH_TYPE_PRICE_DROP;
    }

    protected function snapshotColumn(): string
    {
        return 'last_known_price';
    }

    protected function triggerCode(): string
    {
        return CampaignTriggerInterface::TRIGGER_PRICE_DROP;
    }

    protected function triggerLabel(): string
    {
        return 'price drop';
    }

    protected function loadBatchValues(array $rows): array
    {
        $watches = [];
        foreach ($rows as $row) {
            $watches[(int) $row['entity_id']] = [
                'product_id' => (int) $row['product_id'],
                'customer_id' => $row['customer_id'] !== null ? (int) $row['customer_id'] : null,
                'store_id' => isset($row['store_id']) ? (int) $row['store_id'] : null,
            ];
        }

        return $this->watchedPriceReader->read($watches);
    }

    protected function readCurrentValue(ProductInterface $product, mixed $loadedValue): mixed
    {
        return $loadedValue;
    }

    protected function isNotifiableChange(mixed $oldValue, mixed $newValue): bool
    {
        $oldPrice = $oldValue !== null ? (float) $oldValue : null;

        return $oldPrice !== null && $newValue < $oldPrice;
    }

    protected function triggerPayload(mixed $oldValue, mixed $newValue): array
    {
        return [
            'old_price' => $oldValue !== null ? (float) $oldValue : null,
            'new_price' => $newValue,
        ];
    }
}
