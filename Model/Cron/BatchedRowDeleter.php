<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Cron;

use Magento\Framework\App\ResourceConnection;
use Psr\Log\LoggerInterface;

/**
 * Deletes the rows matching a WHERE in batches instead of one DELETE (AGENTS.md "Performance
 * rules": prunes delete in batches, not in one huge DELETE). One DELETE over hundreds of
 * thousands of rows holds its locks and its undo log until it finishes, blocks the writers of
 * the same table for that time and can run past the cron's interval. Here each round reads up to
 * BATCH_SIZE primary keys matching the WHERE and deletes exactly those, so each statement is
 * short, and a run stops at its deadline; the next run picks up the rest (the WHERE still
 * matches them).
 *
 * The WHERE uses the same array shape as AdapterInterface::delete(): `'expr ?' => value` pairs
 * and bare string expressions, AND-joined.
 */
class BatchedRowDeleter
{
    public const int BATCH_SIZE = 1000;

    /**
     * A prune is a once-a-day housekeeping job; two minutes is far more than a normal day's rows
     * need, and bounded when a store turns a prune on with years of history behind it.
     */
    public const int TIME_BUDGET_SECONDS = 120;

    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly RunTimeBudget $runTimeBudget,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * @return int Unix time by which a prune run starting now must stop - pass it to every
     *   deleteWhere() call of the same run, so the run as a whole stays inside the budget.
     */
    public function deadline(): int
    {
        return $this->runTimeBudget->deadline(self::TIME_BUDGET_SECONDS);
    }

    /**
     * @param array<int|string, string|int|array<int|string>|null> $where
     * @return int number of rows deleted
     */
    public function deleteWhere(string $table, array $where, int $deadline, string $idColumn = 'entity_id'): int
    {
        $connection = $this->resourceConnection->getConnection();
        $tableName = $this->resourceConnection->getTableName($table);

        $select = $connection->select()->from($tableName, [$idColumn])->limit(self::BATCH_SIZE);
        foreach ($where as $condition => $value) {
            if (is_int($condition)) {
                /** @var string $value a bare expression, e.g. 'read_at IS NULL' */
                $select->where($value);
                continue;
            }
            $select->where($condition, $value);
        }

        $deleted = 0;
        while (true) {
            $ids = $connection->fetchCol($select);
            if ($ids === []) {
                return $deleted;
            }

            $deleted += $connection->delete($tableName, [$idColumn . ' IN (?)' => $ids]);

            if (count($ids) < self::BATCH_SIZE) {
                return $deleted;
            }

            if ($this->runTimeBudget->isPast($deadline)) {
                $this->logger->warning(sprintf(
                    'Ordo_Automation: pruning %s stopped after %d s with %d rows deleted; '
                    . 'the rest is deleted on the next run.',
                    $table,
                    self::TIME_BUDGET_SECONDS,
                    $deleted
                ));

                return $deleted;
            }
        }
    }
}
