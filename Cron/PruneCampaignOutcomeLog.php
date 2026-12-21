<?php
declare(strict_types=1);

namespace Ordo\Automation\Cron;

use Magento\Framework\App\ResourceConnection;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\Cron\BatchedRowDeleter;
use Ordo\Automation\Model\Cron\CronRunLogger;
use Ordo\Automation\Model\Cron\RunTimeBudget;

/**
 * Deletes ordo_campaign_outcome_log sends older than the retention that never converted, after
 * adding them to ordo_campaign_outcome_rollup, so campaign totals and split-test results don't
 * change (docs/adr/0137). Converted rows are kept: the revenue report, the customer card and
 * attribution read them per order and per customer.
 *
 * Each batch is counted and deleted in one transaction, with the batch's rows locked, so a row is
 * never both still in the log and in the rollup.
 */
class PruneCampaignOutcomeLog
{
    private const string LOG_TABLE = 'ordo_campaign_outcome_log';
    private const string ROLLUP_TABLE = 'ordo_campaign_outcome_rollup';

    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly Config $config,
        private readonly RunTimeBudget $runTimeBudget,
        private readonly CronRunLogger $cronRunLogger
    ) {
    }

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
            'pruned %d campaign sends with no order older than %d days%s',
            $pruned,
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
        $logTable = $this->resourceConnection->getTableName(self::LOG_TABLE);

        $connection->beginTransaction();
        try {
            /**
             * @var array<int, array{
             *     entity_id: int|string,
             *     campaign_id: int|string,
             *     variant: string|null,
             *     is_holdout: int|string
             * }> $rows
             */
            $rows = $connection->fetchAll(
                $connection->select()
                    ->from($logTable, ['entity_id', 'campaign_id', 'variant', 'is_holdout'])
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

            $counts = [];
            foreach ($rows as $row) {
                $key = $row['campaign_id'] . '|' . ($row['variant'] ?? '') . '|' . (int) $row['is_holdout'];
                $counts[$key] ??= [
                    'campaign_id' => (int) $row['campaign_id'],
                    'variant' => (string) ($row['variant'] ?? ''),
                    'is_holdout' => (int) $row['is_holdout'],
                    'sent' => 0,
                ];
                $counts[$key]['sent']++;
            }

            $connection->insertOnDuplicate(
                $this->resourceConnection->getTableName(self::ROLLUP_TABLE),
                array_values($counts),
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
