<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\ProductPerformance;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\FlagManager;

/**
 * Keeps ordo_product_performance.purchase_count (units ordered per SKU, canceled orders excluded)
 * current for the Product Performance report, so the report never groups the whole
 * sales_order_item history inside an admin request (8 s page + 6 s count on 500k orders).
 * Called by Cron\CalculateProductPerformance every 30 minutes.
 *
 * Two passes, both bounded:
 *
 * - New orders: orders past a sales_order.entity_id watermark, a batch of order ids at a time,
 *   are added to the running totals (canceled ones skipped). At most MAX_ORDER_BATCHES per run;
 *   the next run continues from the watermark.
 * - Cancellations: an order counted earlier and canceled later must stop counting. Orders
 *   canceled since the last run (sales_order.updated_at, indexed) give the SKUs to recount, and
 *   those SKUs' totals are recalculated from scratch over the already-counted orders. A recount
 *   is idempotent, so seeing the same canceled order again on a later run does no harm. The SKU
 *   set is bounded by the catalog and recounted in chunks.
 *
 * Only SKUs up to 64 characters are counted - the length of catalog_product_entity.sku and of
 * this table's sku column; a longer order line SKU can never match a catalog product anyway.
 */
class PurchaseCountUpdater
{
    private const string TABLE = 'ordo_product_performance';
    public const string ORDER_WATERMARK_FLAG = 'ordo_automation_product_performance_order_watermark';
    private const string CANCEL_WATERMARK_FLAG = 'ordo_automation_product_performance_cancel_watermark';
    private const int ORDER_BATCH_SIZE = 5000;
    private const int MAX_ORDER_BATCHES = 100;
    private const int SKU_CHUNK_SIZE = 500;
    private const int MAX_SKU_LENGTH = 64;
    private const string CONFIGURABLE_TYPE = 'configurable';

    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly FlagManager $flagManager
    ) {
    }

    /**
     * @return array{orders: int, recounted_skus: int}
     */
    public function update(): array
    {
        $connection = $this->resourceConnection->getConnection();
        // Captured before either pass: a cancellation that lands while this run works is
        // picked up by the next run instead of slipping between the two watermarks.
        $now = (string) $connection->fetchOne('SELECT NOW()');

        $orders = $this->addNewOrders($connection);
        $recountedSkus = $this->recountCanceledOrderSkus($connection, $now);

        return ['orders' => $orders, 'recounted_skus' => $recountedSkus];
    }

    private function addNewOrders(AdapterInterface $connection): int
    {
        $orderTable = $this->resourceConnection->getTableName('sales_order');
        $watermark = (int) $this->flagManager->getFlagData(self::ORDER_WATERMARK_FLAG);
        $processed = 0;

        for ($batch = 0; $batch < self::MAX_ORDER_BATCHES; $batch++) {
            /** @var list<int|string> $ids order ids, as the database returns them */
            $ids = $connection->fetchCol(
                $connection->select()
                    ->from($orderTable, ['entity_id'])
                    ->where('entity_id > ?', $watermark)
                    ->order('entity_id ASC')
                    ->limit(self::ORDER_BATCH_SIZE)
            );
            $orderIds = array_map('intval', $ids);
            if ($orderIds === []) {
                break;
            }

            $upTo = $orderIds[count($orderIds) - 1];
            $this->upsertPurchases(
                $connection,
                $this->purchasesSelect($connection)
                    ->where('o.entity_id > ?', $watermark)
                    ->where('o.entity_id <= ?', $upTo),
                '%s.purchase_count + VALUES(purchase_count)'
            );

            $watermark = $upTo;
            $processed += count($orderIds);
            $this->flagManager->saveFlag(self::ORDER_WATERMARK_FLAG, $watermark);

            if (count($orderIds) < self::ORDER_BATCH_SIZE) {
                break;
            }
        }

        return $processed;
    }

    private function recountCanceledOrderSkus(AdapterInterface $connection, string $now): int
    {
        $since = $this->flagManager->getFlagData(self::CANCEL_WATERMARK_FLAG);
        if (!is_string($since) || $since === '') {
            // First run: every order counted so far was counted in its current state, so
            // there is nothing canceled-after-counting to correct yet.
            $this->flagManager->saveFlag(self::CANCEL_WATERMARK_FLAG, $now);

            return 0;
        }

        $countedUpTo = (int) $this->flagManager->getFlagData(self::ORDER_WATERMARK_FLAG);
        $skus = $connection->fetchCol(
            $connection->select()
                ->distinct()
                ->from(['o' => $this->resourceConnection->getTableName('sales_order')], [])
                ->joinInner(
                    ['oi' => $this->resourceConnection->getTableName('sales_order_item')],
                    'oi.order_id = o.entity_id',
                    ['sku' => 'oi.sku']
                )
                ->where('o.updated_at >= ?', $since)
                ->where('o.state = ?', 'canceled')
                ->where('o.entity_id <= ?', $countedUpTo)
                ->where('CHAR_LENGTH(oi.sku) <= ?', self::MAX_SKU_LENGTH)
        );

        $table = $this->resourceConnection->getTableName(self::TABLE);
        foreach (array_chunk($skus, self::SKU_CHUNK_SIZE) as $chunk) {
            $connection->beginTransaction();
            try {
                // Zero first: a SKU whose only purchases were canceled has no row in the
                // recount below and must drop to 0.
                $connection->update($table, ['purchase_count' => 0], ['sku IN (?)' => $chunk]);
                $this->upsertPurchases(
                    $connection,
                    $this->purchasesSelect($connection)
                        ->where('oi.sku IN (?)', $chunk)
                        ->where('o.entity_id <= ?', $countedUpTo),
                    'VALUES(purchase_count)'
                );
                $connection->commit();
            } catch (\Throwable $e) {
                $connection->rollBack();
                throw $e;
            }
        }

        // Only after every chunk committed: a failed run retries the same cancellations.
        $this->flagManager->saveFlag(self::CANCEL_WATERMARK_FLAG, $now);

        return count($skus);
    }

    /**
     * Units ordered per SKU over non-canceled orders - the same order/order item join and
     * cancel rule the report used to run live. Callers add the order range or SKU filter.
     *
     * A configurable product is two order lines, itself and the chosen variant, both with the
     * variant's SKU and quantity; only the variant's line counts. A bundle's own line has its own SKU.
     */
    private function purchasesSelect(AdapterInterface $connection): Select
    {
        return $connection->select()
            ->from(['o' => $this->resourceConnection->getTableName('sales_order')], [])
            ->joinInner(
                ['oi' => $this->resourceConnection->getTableName('sales_order_item')],
                'oi.order_id = o.entity_id',
                ['sku' => 'oi.sku', 'purchase_count' => new \Zend_Db_Expr('SUM(oi.qty_ordered)')]
            )
            ->where('o.state != ?', 'canceled')
            ->where('oi.product_type IS NULL OR oi.product_type != ?', self::CONFIGURABLE_TYPE)
            ->where('CHAR_LENGTH(oi.sku) <= ?', self::MAX_SKU_LENGTH)
            ->group('oi.sku');
    }

    private function upsertPurchases(
        AdapterInterface $connection,
        Select $purchases,
        string $onDuplicate
    ): void {
        $table = $connection->quoteIdentifier($this->resourceConnection->getTableName(self::TABLE));
        // The target column is qualified: the SELECT also has a purchase_count column.
        $connection->query(sprintf(
            'INSERT INTO %1$s (sku, purchase_count) %2$s ON DUPLICATE KEY UPDATE %1$s.purchase_count = %3$s',
            $table,
            $purchases->assemble(),
            sprintf($onDuplicate, $table)
        ));
    }
}
