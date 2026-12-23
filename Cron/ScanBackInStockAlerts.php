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
use Ordo\Automation\Model\PriceWatch\SalableProductReader;

/**
 * The back-in-stock counterpart to Cron\ScanPriceDropAlerts, same shape: scans
 * ordo_price_watch_subscription rows with watch_type `back_in_stock` and no notified_at yet,
 * loads each watched product's current salable status, and dispatches a `back_in_stock`
 * campaign trigger the first time it transitions from out-of-stock to in-stock relative to the
 * row's own last_known_in_stock — never on every scan while the product simply stays in stock.
 *
 * Guest watches (no customer_id) still get their last_known_in_stock refreshed every run; a guest
 * never dispatches a campaign trigger (every condition/action a campaign can run assumes a
 * customer_id), but one that gave an email at registration gets notified directly instead — see
 * AbstractPriceWatchScanCron/GuestPriceWatchNotifier, same as ScanPriceDropAlerts.
 *
 * The shared scan/claim/dispatch mechanics (batching, crash-safe claim-before-dispatch, guest
 * exclusion, logging) live in AbstractPriceWatchScanCron — this class only supplies the
 * stock-specific comparison.
 */
class ScanBackInStockAlerts extends AbstractPriceWatchScanCron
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
        private readonly SalableProductReader $salableProductReader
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
        return PriceWatchSubscription::WATCH_TYPE_BACK_IN_STOCK;
    }

    protected function snapshotColumn(): string
    {
        return 'last_known_in_stock';
    }

    protected function triggerCode(): string
    {
        return CampaignTriggerInterface::TRIGGER_BACK_IN_STOCK;
    }

    protected function triggerLabel(): string
    {
        return 'back in stock';
    }

    protected function loadBatchValues(array $rows): array
    {
        $salable = $this->salableProductReader->read(
            array_map(static fn (array $row): int => (int) $row['product_id'], $rows)
        );

        $values = [];
        foreach ($rows as $row) {
            $values[(int) $row['entity_id']] = isset($salable[(int) $row['product_id']]);
        }

        return $values;
    }

    protected function readCurrentValue(ProductInterface $product, mixed $loadedValue): mixed
    {
        // isSalable() still tells whether the product is enabled and, for a configurable one, has variants.
        return $loadedValue === true && $product->isSalable();
    }

    protected function isNotifiableChange(mixed $oldValue, mixed $newValue): bool
    {
        $oldInStock = $oldValue !== null ? (bool) $oldValue : null;

        return $oldInStock === false && $newValue === true;
    }

    protected function triggerPayload(mixed $oldValue, mixed $newValue): array
    {
        return [
            'old_in_stock' => $oldValue !== null ? (bool) $oldValue : null,
            'new_in_stock' => $newValue,
        ];
    }
}
