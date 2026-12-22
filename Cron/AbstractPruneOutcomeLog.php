<?php
declare(strict_types=1);

namespace Ordo\Automation\Cron;

use Magento\Framework\App\ResourceConnection;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\Cron\BatchedRowDeleter;
use Ordo\Automation\Model\Cron\CronRunLogger;
use Ordo\Automation\Model\Cron\RunTimeBudget;

/**
 * Deletes the sends of an outcome log that are older than the retention and never led to an order,
 * after adding them to that log's rollup table, so all-time totals don't change (docs/adr/0137).
 * Rows with an order are kept.
 *
 * Each batch is counted and deleted in one transaction, with the batch's rows locked, so a row is
 * never both still in the log and in the rollup.
 */
abstract class AbstractPruneOutcomeLog
{
    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly Config $config,
        private readonly RunTimeBudget $runTimeBudget,
        private readonly CronRunLogger $cronRunLogger
    ) {
    }

    abstract protected function logTable(): string;

    abstract protected function rollupTable(): string;

    /**
     * @return string what a pruned row is called in the cron log, e.g. "campaign sends"
     */
    abstract protected function rowLabel(): string;

    /**
     * @return string[] the log columns toRollupKey() reads
     */
    abstract protected function keyColumns(): array;

    /**
     * @param array<string, int|string|null> $row
     * @return array<string, int|string> the rollup table's primary key columns for this log row
     */
    abstract protected function toRollupKey(array $row): array;

    public function execute(): void
    {
        $retentionDays = $this->config->getCampaignOutcomeRetentionDays();
        $cutoff = date('Y-m-d H:i:s', (int) strtotime("-{$retentionDays} days"));
        $deadline = $this->runTimeBudget->deadline(BatchedRowDeleter::TIME_BUDGET_SECONDS);

        $pruned = 0;
        $outOfTime = false;
        do {
            $batch = $this->pruneBatch($cutoff);
            $pruned += $batch;
            if ($batch === BatchedRowDeleter::BATCH_SIZE && $this->runTimeBudget->isPast($deadline)) {
                $outOfTime = true;
                break;
            }
        } while ($batch === BatchedRowDeleter::BATCH_SIZE);

        $this->cronRunLogger->logSummary(sprintf(
            'pruned %d %s with no order older than %d days%s',
            $pruned,
            $this->rowLabel(),
            $retentionDays,
            $outOfTime ? ', continuing next run' : ''
        ));
    }

    /**
     * @return int rows moved from the log into the rollup
     */
    private function pruneBatch(string $cutoff): int
    {
        $connection = $this->resourceConnection->getConnection();
        $logTable = $this->resourceConnection->getTableName($this->logTable());

        $connection->beginTransaction();
        try {
            /** @var array<int, array<string, int|string|null>> $rows */
            $rows = $connection->fetchAll(
                $connection->select()
                    ->from($logTable, ['entity_id', ...$this->keyColumns()])
                    ->where('sent_at < ?', $cutoff)
                    ->where('acted_at IS NULL')
                    ->order('sent_at')
                    ->limit(BatchedRowDeleter::BATCH_SIZE)
                    ->forUpdate(true)
            );
            if ($rows === []) {
                $connection->commit();

                return 0;
            }

            $keys = [];
            $sent = [];
            foreach ($rows as $row) {
                $rollupKey = $this->toRollupKey($row);
                $key = implode('|', $rollupKey);
                $keys[$key] = $rollupKey;
                $sent[$key] = ($sent[$key] ?? 0) + 1;
            }

            $counts = [];
            foreach ($keys as $key => $rollupKey) {
                $counts[] = $rollupKey + ['sent' => $sent[$key]];
            }

            $connection->insertOnDuplicate(
                $this->resourceConnection->getTableName($this->rollupTable()),
                $counts,
                ['sent' => new \Zend_Db_Expr('sent + VALUES(sent)')]
            );
            $connection->delete($logTable, ['entity_id IN (?)' => array_column($rows, 'entity_id')]);
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }

        return count($rows);
    }
}
