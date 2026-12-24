<?php
declare(strict_types=1);

namespace Ordo\Automation\Cron;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\FlagManager;
use Ordo\Automation\Model\Cron\CronRunLogger;
use Ordo\Automation\Model\ProductPerformance\AbandonRateUpdater;
use Ordo\Automation\Model\ProductPerformance\PurchaseCountUpdater;

/**
 * Keeps ordo_product_performance.view_count current by reading ordo_visitor_event
 * incrementally — not a full rescan like CalculateReorderCycle, since this only needs a running
 * SUM per SKU, not per-order date history. Must stay well ahead of PruneVisitorEvents (runs once
 * daily at 04:00, this cron every 30 minutes — see etc/crontab.xml), or a view could be deleted
 * from ordo_visitor_event before ever being counted.
 *
 * Also keeps ordo_product_performance.purchase_count current (Model\ProductPerformance\
 * PurchaseCountUpdater), so the Product Performance report reads stored numbers instead of
 * grouping the whole order item history on every load, and its abandon_rate
 * (Model\ProductPerformance\AbandonRateUpdater).
 */
class CalculateProductPerformance
{
    private const string TABLE = 'ordo_product_performance';
    private const string FLAG_CODE = 'ordo_automation_product_performance_watermark';
    private const int BATCH_SIZE = 1000;

    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly FlagManager $flagManager,
        private readonly CronRunLogger $cronRunLogger,
        private readonly PurchaseCountUpdater $purchaseCountUpdater,
        private readonly AbandonRateUpdater $abandonRateUpdater
    ) {
    }

    public function execute(): void
    {
        $connection = $this->resourceConnection->getConnection();
        $eventTable = $this->resourceConnection->getTableName('ordo_visitor_event');

        $watermark = (int) ($this->flagManager->getFlagData(self::FLAG_CODE) ?? 0);
        $processed = 0;

        while (true) {
            $select = $connection->select()
                ->from($eventTable, ['entity_id', 'event_key'])
                ->where('event_type = ?', 'product_view')
                ->where('event_key IS NOT NULL')
                ->where('entity_id > ?', $watermark)
                ->order('entity_id ASC')
                ->limit(self::BATCH_SIZE);

            /** @var array<int, array{entity_id: int|string, event_key: string}> $rows */
            $rows = $connection->fetchAll($select);
            if ($rows === []) {
                break;
            }

            $viewCountsBySku = [];
            foreach ($rows as $row) {
                $viewCountsBySku[$row['event_key']] = ($viewCountsBySku[$row['event_key']] ?? 0) + 1;
                $watermark = max($watermark, (int) $row['entity_id']);
            }

            $this->flushCounts($viewCountsBySku);
            $processed += count($rows);

            $this->flagManager->saveFlag(self::FLAG_CODE, $watermark);

            if (count($rows) < self::BATCH_SIZE) {
                break;
            }
        }

        $purchases = $this->purchaseCountUpdater->update();
        $rates = $this->abandonRateUpdater->update();

        $this->cronRunLogger->logSummary(sprintf(
            'counted %d product view(s), %d new order(s), recounted %d SKU(s) after cancellations, '
            . 'updated the abandon rate of %d product(s)',
            $processed,
            $purchases['orders'],
            $purchases['recounted_skus'],
            $rates
        ));
    }

    /**
     * @param non-empty-array<string, int> $viewCountsBySku its only caller, execute()'s own
     *     loop, never builds this from an empty $rows (the loop breaks before calling this at
     *     all when $rows is empty) - no empty-array guard needed here.
     */
    private function flushCounts(array $viewCountsBySku): void
    {
        $connection = $this->resourceConnection->getConnection();
        $table = $this->resourceConnection->getTableName(self::TABLE);

        // One multi-row upsert per batch instead of one per SKU: the ON DUPLICATE KEY UPDATE
        // expression adds each row's own VALUES(view_count) to the stored count, so a SKU already
        // present is incremented, not overwritten.
        $rows = [];
        foreach ($viewCountsBySku as $sku => $count) {
            $rows[] = ['sku' => (string) $sku, 'view_count' => $count];
        }

        $connection->insertOnDuplicate(
            $table,
            $rows,
            ['view_count' => new \Zend_Db_Expr('view_count + VALUES(view_count)')]
        );
    }
}
