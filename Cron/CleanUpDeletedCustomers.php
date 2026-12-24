<?php
declare(strict_types=1);

namespace Ordo\Automation\Cron;

use Magento\Framework\App\ResourceConnection;
use Ordo\Automation\Model\Cron\BatchedRowDeleter;
use Ordo\Automation\Model\Cron\CronRunLogger;
use Ordo\Automation\Model\Cron\RunTimeBudget;
use Ordo\Automation\Model\Gdpr\CustomerDataTableProvider;

/**
 * Deletes the Ordo data of customers deleted in Magento, noted by Observer\RememberDeletedCustomer.
 * A customer's note is removed only after all of their rows are gone, so a run that is out of time
 * or fails is continued by the next one. See docs/adr/0166.
 */
class CleanUpDeletedCustomers
{
    /** entity_id is the id the customer had. */
    public const string TABLE = 'ordo_deleted_customer';

    /** Some tables have no index on customer_id, so customers are cleaned up many at a time. */
    private const int CUSTOMERS_PER_ROUND = 500;

    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly CustomerDataTableProvider $tableProvider,
        private readonly BatchedRowDeleter $batchedRowDeleter,
        private readonly RunTimeBudget $runTimeBudget,
        private readonly CronRunLogger $cronRunLogger
    ) {
    }

    public function execute(): void
    {
        $deadline = $this->batchedRowDeleter->deadline();
        $customers = 0;
        $rows = 0;

        do {
            $customerIds = $this->nextCustomerIds();
            if ($customerIds === []) {
                break;
            }

            $rows += $this->deleteRowsOf($customerIds, $deadline);
            if ($this->runTimeBudget->isPast($deadline)) {
                // Some rows may be left, so the notes stay for the next run.
                break;
            }

            $this->resourceConnection->getConnection()->delete(
                $this->resourceConnection->getTableName(self::TABLE),
                ['entity_id IN (?)' => $customerIds]
            );
            $customers += count($customerIds);
        } while (count($customerIds) === self::CUSTOMERS_PER_ROUND);

        if ($customers > 0 || $rows > 0) {
            $this->cronRunLogger->logSummary(
                sprintf('deleted %d row(s) of customers deleted in Magento, %d customer(s) done', $rows, $customers)
            );
        }
    }

    /**
     * @return int[]
     */
    private function nextCustomerIds(): array
    {
        $connection = $this->resourceConnection->getConnection();

        $customerIds = [];
        foreach ($connection->fetchCol(
            $connection->select()
                ->from($this->resourceConnection->getTableName(self::TABLE), ['entity_id'])
                ->order('entity_id')
                ->limit(self::CUSTOMERS_PER_ROUND)
        ) as $customerId) {
            if (is_numeric($customerId)) {
                $customerIds[] = (int) $customerId;
            }
        }

        return $customerIds;
    }

    /**
     * @param int[] $customerIds
     */
    private function deleteRowsOf(array $customerIds, int $deadline): int
    {
        $rows = 0;
        foreach ($this->tableProvider->getTablesToCleanAfterDeletion() as $table => $idColumn) {
            $rows += $this->batchedRowDeleter->deleteWhere(
                $table,
                ['customer_id IN (?)' => $customerIds],
                $deadline,
                $idColumn
            );
        }
        foreach (array_keys(CustomerDataTableProvider::REFERRAL_EXPORT_COLUMNS) as $column) {
            $rows += $this->batchedRowDeleter->deleteWhere(
                CustomerDataTableProvider::REFERRAL_TABLE,
                [$column . ' IN (?)' => $customerIds],
                $deadline
            );
        }

        return $rows;
    }
}
