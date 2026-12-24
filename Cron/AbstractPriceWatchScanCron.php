<?php
declare(strict_types=1);

namespace Ordo\Automation\Cron;

use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\App\ResourceConnection;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\CampaignDispatcher;
use Ordo\Automation\Model\Cron\CronRunLogger;
use Ordo\Automation\Model\Cron\CustomerStoreFilter;
use Ordo\Automation\Model\Cron\RunTimeBudget;
use Ordo\Automation\Model\Cron\StoreSettingGroups;
use Ordo\Automation\Model\PriceWatch\GuestPriceWatchNotifier;

/**
 * Shared scan/claim/dispatch skeleton for the ordo_price_watch_subscription scan crons
 * (ScanPriceDropAlerts, ScanBackInStockAlerts) — both scan the same table for a given watch_type
 * with no notified_at yet, load each watched product, and dispatch a campaign trigger the first
 * time the tracked value genuinely changes for the better relative to the row's own last-known
 * snapshot, never again on every scan while it stays that way. Only what "changed" means (price
 * vs. stock) and the snapshot column differ between the two — everything else (batching, the
 * claim-before-dispatch crash safety, logging) is identical and lives here once.
 *
 * A known customer dispatches through the campaign engine (CampaignDispatcher), same as every
 * other trigger. A guest (no customer_id) can't — every condition/action a campaign can run
 * assumes a real customer_id — so a guest watch with a captured guest_email instead gets a direct
 * notification via GuestPriceWatchNotifier, and a guest watch with no email on file just has its
 * snapshot refreshed, exactly as before this class supported guest_email at all.
 */
abstract class AbstractPriceWatchScanCron
{
    private const string TABLE = 'ordo_price_watch_subscription';

    /** Two of these crons run every 15 minutes; what one doesn't reach goes first next time. */
    private const int RUN_SECONDS = 240;

    public function __construct(
        private readonly Config $config,
        private readonly ResourceConnection $resourceConnection,
        private readonly ProductRepositoryInterface $productRepository,
        private readonly SearchCriteriaBuilder $searchCriteriaBuilder,
        private readonly CampaignDispatcher $campaignDispatcher,
        private readonly GuestPriceWatchNotifier $guestPriceWatchNotifier,
        private readonly CronRunLogger $cronRunLogger,
        private readonly RunTimeBudget $runTimeBudget,
        private readonly StoreSettingGroups $storeSettingGroups,
        private readonly CustomerStoreFilter $customerStoreFilter
    ) {
    }

    /**
     * @return string the watch_type this cron scans (PriceWatchSubscription::WATCH_TYPE_*).
     */
    abstract protected function watchType(): string;

    /**
     * @return string the row column this cron reads/writes its last-known snapshot into.
     */
    abstract protected function snapshotColumn(): string;

    /**
     * @return string the campaign trigger code to dispatch on a genuine, notifiable change
     *   (CampaignTriggerInterface::TRIGGER_*).
     */
    abstract protected function triggerCode(): string;

    /**
     * @return string a short, human-readable noun phrase for log messages (e.g. "price drop").
     */
    abstract protected function triggerLabel(): string;

    /**
     * The current value to compare against the row's snapshot (e.g. the price this watcher pays, or
     * whether the product is currently salable). Null when there is none to compare: the row is left
     * as it is until the next scan.
     *
     * @param mixed $loadedValue what loadBatchValues() returned for this row, null if nothing
     */
    abstract protected function readCurrentValue(ProductInterface $product, mixed $loadedValue): mixed;

    /**
     * @param mixed $oldValue the row's raw snapshot value before this scan (null if never set)
     * @param mixed $newValue this scan's freshly read value, as returned by readCurrentValue()
     */
    abstract protected function isNotifiableChange(mixed $oldValue, mixed $newValue): bool;

    /**
     * @return array<string, mixed> the campaign trigger payload's change-specific fields, merged
     *   with customer_id/product_id.
     */
    abstract protected function triggerPayload(mixed $oldValue, mixed $newValue): array;

    /**
     * Values that must be loaded for the whole batch at once, because they are not on the product.
     *
     * @param array<int, array{
     *     entity_id: int|string,
     *     customer_id: int|string|null,
     *     guest_email: string|null,
     *     store_id: int|string|null,
     *     product_id: int|string
     * }> $rows
     * @return array<int, mixed> by the row's entity_id
     */
    abstract protected function loadBatchValues(array $rows): array;

    public function execute(): void
    {
        // On or off is the only setting read per store view, so there is at most one group.
        $groups = $this->storeSettingGroups->group(
            fn (int $storeId): ?array => $this->config->isPriceWatchEnabled($storeId) ? [] : null
        );
        if ($groups === []) {
            return;
        }

        // One run visits every watch once, batch by batch: with a single batch per run, 20,000
        // watches took a day to get through and a short sale could end before its turn came.
        $deadline = $this->runTimeBudget->deadline(self::RUN_SECONDS);
        $batchSize = $this->config->getPriceWatchScanBatchSize();

        $dispatched = 0;
        $seen = [];
        do {
            // A row this run has already read means the rotation has come full circle.
            $rows = array_filter(
                $this->fetchBatch($batchSize, $groups[0]['storeIds']),
                static fn (array $row): bool => !isset($seen[(int) $row['entity_id']])
            );
            foreach ($rows as $row) {
                $seen[(int) $row['entity_id']] = true;
            }
            $dispatched += $this->scanBatch($rows, $deadline);
        } while (count($rows) === $batchSize && !$this->runTimeBudget->isPast($deadline));

        $this->cronRunLogger->logSummary(sprintf('dispatched %d %s triggers', $dispatched, $this->triggerLabel()));
    }

    /**
     * @param list<int>|null $storeIds
     * @return array<int, array{
     *     entity_id: int|string,
     *     customer_id: int|string|null,
     *     guest_email: string|null,
     *     store_id: int|string|null,
     *     product_id: int|string
     * }>
     */
    private function fetchBatch(int $batchSize, ?array $storeIds): array
    {
        $connection = $this->resourceConnection->getConnection();

        $select = $connection->select()
            ->from(
                $this->resourceConnection->getTableName(self::TABLE),
                ['entity_id', 'customer_id', 'guest_email', 'store_id', 'product_id', $this->snapshotColumn()]
            )
            ->where('watch_type = ?', $this->watchType())
            ->where('notified_at IS NULL')
            // Rotating cursor, not a fixed 'entity_id ASC' page: rows with no change are never
            // claimed, so a fixed order would rescan the same first batch every time and starve
            // every watch beyond it forever. Ordering by last_scanned_at (NULLs sort first under
            // ASC - never-scanned rows go first) and stamping it on every scanned row rotates the
            // whole table through the batch window. Rows stamped in the same second (or never) are
            // read product by product, so a product is loaded in one or two batches, not in dozens.
            ->order(['last_scanned_at ASC', 'product_id ASC'])
            ->limit($batchSize);
        if ($storeIds !== null) {
            // The default store view decides for a guest watch from before the store view was stored.
            $guests = 'store_id IN (' . implode(', ', $storeIds) . ')'
                . ($this->config->isPriceWatchEnabled() ? ' OR store_id IS NULL' : '');
            $customers = $this->customerStoreFilter->condition('customer_id', $storeIds);
            $select->where("(customer_id IS NULL AND ({$guests})) OR {$customers}");
        }

        /**
         * @var array<int, array{
         *     entity_id: int|string,
         *     customer_id: int|string|null,
         *     guest_email: string|null,
         *     store_id: int|string|null,
         *     product_id: int|string
         * }> $rows
         */
        $rows = $connection->fetchAll($select);

        return $rows;
    }

    /**
     * @param array<int, array{
     *     entity_id: int|string,
     *     customer_id: int|string|null,
     *     guest_email: string|null,
     *     store_id: int|string|null,
     *     product_id: int|string
     * }> $rows
     * @return int how many triggers or guest notifications were sent
     */
    private function scanBatch(array $rows, int $deadline): int
    {
        $productMap = $this->loadProductMap($rows);
        $loadedValues = $this->loadBatchValues($rows);

        $dispatched = 0;
        $unstamped = [];
        foreach ($rows as $row) {
            if ($this->runTimeBudget->isPast($deadline)) {
                break;
            }

            try {
                if ($this->processRow($row, $productMap, $loadedValues, $unstamped)) {
                    $dispatched++;
                }
            } catch (\Throwable $e) {
                // A failing row must move to the back too, or this run would fetch it again.
                $unstamped[] = (int) $row['entity_id'];
                $this->cronRunLogger->logFailure(
                    sprintf('scan %s watch subscription #%d', $this->triggerLabel(), (int) $row['entity_id']),
                    $e
                );
            }
        }

        if ($unstamped !== []) {
            $this->updateRows($unstamped, ['last_scanned_at' => date('Y-m-d H:i:s')]);
        }

        return $dispatched;
    }

    /**
     * @param array<int, array{
     *     entity_id: int|string,
     *     customer_id: int|string|null,
     *     guest_email: string|null,
     *     store_id: int|string|null,
     *     product_id: int|string
     * }> $rows
     * @return array<int, Product> product_id => product, for every distinct product_id among $rows
     *   that still exists - watch rows are per customer+product, so a single batch can watch the
     *   same product many times over; loading each row's product individually would repeat the
     *   same product load once per watcher instead of once per distinct product.
     */
    private function loadProductMap(array $rows): array
    {
        $productIds = array_values(array_unique(
            array_map(static fn (array $row): int => (int) $row['product_id'], $rows)
        ));
        if ($productIds === []) {
            return [];
        }

        $searchCriteria = $this->searchCriteriaBuilder->addFilter('entity_id', $productIds, 'in')->create();

        $productMap = [];
        /** @var Product $product ProductRepositoryInterface::getList() always returns concrete
         *  Product models in practice — only the interface is declared, same reasoning
         *  PriceWatchSubscriptionManager::register() applies. Narrowed here (not just cast) so it
         *  type-checks against GuestPriceWatchNotifier::notify()'s concrete Product parameter. */
        foreach ($this->productRepository->getList($searchCriteria)->getItems() as $product) {
            $productMap[(int) $product->getId()] = $product;
        }

        return $productMap;
    }

    /**
     * @param array{
     *     entity_id: int|string,
     *     customer_id: int|string|null,
     *     guest_email: string|null,
     *     store_id: int|string|null,
     *     product_id: int|string
     * } $row
     * @param array<int, Product> $productMap
     * @param array<int, mixed> $loadedValues
     * @param int[] $unstamped collects the rows whose cursor the caller stamps in one query
     * @return bool whether a campaign trigger or a guest notification was actually sent for this row
     */
    private function processRow(array $row, array $productMap, array $loadedValues, array &$unstamped): bool
    {
        $entityId = (int) $row['entity_id'];
        $productId = (int) $row['product_id'];
        $snapshotColumn = $this->snapshotColumn();
        $oldValue = $row[$snapshotColumn] ?? null;

        $product = $productMap[$productId] ?? null;
        if ($product === null) {
            // Product deleted since this watch was registered - nothing left to compare against.
            // Still advance the cursor: left unstamped, this orphaned row would sit at the front
            // of the last_scanned_at ASC order forever and shrink the usable batch window.
            $unstamped[] = $entityId;
            return false;
        }

        $newValue = $this->readCurrentValue($product, $loadedValues[$entityId] ?? null);
        if ($newValue === null) {
            $unstamped[] = $entityId;
            return false;
        }

        $isNotifiable = $this->isNotifiableChange($oldValue, $newValue);
        $customerId = !empty($row['customer_id']) ? (int) $row['customer_id'] : null;
        $guestEmail = !empty($row['guest_email']) ? (string) $row['guest_email'] : null;
        $guestStoreId = isset($row['store_id']) ? (int) $row['store_id'] : null;

        if ($isNotifiable && $customerId !== null) {
            return $this->claimAndRun($entityId, $oldValue, $newValue, function () use (
                $customerId,
                $productId,
                $product,
                $oldValue,
                $newValue
            ): void {
                $payload = $this->triggerPayload($oldValue, $newValue);
                if (!$this->campaignDispatcher->hasCampaignsForTrigger($this->triggerCode())) {
                    // The customer asked for this alert: with no campaign to send it, they get the
                    // email a guest gets, or the watch would be used up without a word.
                    $this->guestPriceWatchNotifier->notifyCustomer(
                        $customerId,
                        $product,
                        $this->watchType(),
                        $payload
                    );
                    return;
                }
                $this->campaignDispatcher->dispatch(
                    $this->triggerCode(),
                    array_merge(['customer_id' => $customerId, 'product_id' => $productId], $payload)
                );
            });
        }

        if ($isNotifiable && $guestEmail !== null) {
            // Only reachable when customer_id was null - the branch above already claims/returns
            // for every notifiable row with a known customer.
            return $this->claimAndRun($entityId, $oldValue, $newValue, function () use (
                $guestEmail,
                $guestStoreId,
                $product,
                $oldValue,
                $newValue
            ): void {
                $this->guestPriceWatchNotifier->notify(
                    $guestEmail,
                    $product,
                    $this->watchType(),
                    $this->triggerPayload($oldValue, $newValue),
                    $guestStoreId
                );
            });
        }

        // No notifiable change yet, or a guest watch with no email on file - advance the cursor,
        // and refresh the snapshot only when the observed value actually moved: most rows are
        // unchanged on most ticks, and rewriting an identical snapshot is a pointless write.
        if ($this->snapshotChanged($oldValue, $newValue)) {
            $this->updateRows([$entityId], [
                'last_scanned_at' => date('Y-m-d H:i:s'),
                $snapshotColumn => $newValue,
            ]);
        } else {
            $unstamped[] = $entityId;
        }

        return false;
    }

    /**
     * Claim (set notified_at) BEFORE running $action, not after - a crash between a successful
     * dispatch/notify and the claim write must never cause a duplicate trigger on the next tick.
     * The claim is conditional (claim(), affected rows checked): of two overlapping runs that
     * both selected this row, only the one whose UPDATE actually matched may run $action. If
     * $action itself then throws, the claim is rolled back - notified_at AND the snapshot the claim
     * overwrote - so this row is retried next run: restoring only notified_at would leave the new
     * value as the snapshot, the next scan would see no change, and the alert would be lost for good.
     * Shared by both processRow() branches (known customer vs. guest email), which otherwise
     * differed only in which action they ran.
     */
    private function claimAndRun(int $entityId, mixed $oldValue, mixed $newValue, callable $action): bool
    {
        if (!$this->claim($entityId, $newValue)) {
            return false;
        }

        try {
            $action();
        } catch (\Throwable $e) {
            $this->unclaim($entityId, $oldValue);
            throw $e;
        }

        return true;
    }

    /**
     * @return bool true only when this process's conditional UPDATE actually claimed the row -
     *   same affected-rows check as ResourceModel\Campaign\ScheduledAction::claim(); a concurrent
     *   overlapping run that already set notified_at makes this return false, and the caller must
     *   not dispatch.
     */
    private function claim(int $entityId, mixed $newValue): bool
    {
        $connection = $this->resourceConnection->getConnection();
        $table = $this->resourceConnection->getTableName(self::TABLE);
        $now = date('Y-m-d H:i:s');

        $affectedRows = (int) $connection->update(
            $table,
            [$this->snapshotColumn() => $newValue, 'notified_at' => $now, 'last_scanned_at' => $now],
            $connection->quoteInto('entity_id = ?', $entityId) . ' AND notified_at IS NULL'
        );

        return $affectedRows === 1;
    }

    private function unclaim(int $entityId, mixed $oldValue): void
    {
        $this->updateRows([$entityId], [$this->snapshotColumn() => $oldValue, 'notified_at' => null]);
    }

    /**
     * @param int[] $entityIds
     * @param array<string, mixed> $data
     */
    private function updateRows(array $entityIds, array $data): void
    {
        $connection = $this->resourceConnection->getConnection();
        $table = $this->resourceConnection->getTableName(self::TABLE);

        $connection->update($table, $data, ['entity_id IN (?)' => $entityIds]);
    }

    private function snapshotChanged(mixed $oldValue, mixed $newValue): bool
    {
        if ($oldValue === null) {
            return true;
        }

        // Loose by design: $oldValue is the raw DB value ('100.0000', '1'), $newValue the typed
        // PHP value (100.0, true) - a strict comparison would see every row as changed and
        // rewrite every snapshot on every tick, which is exactly what this check avoids.
        return $oldValue != $newValue;
    }
}
