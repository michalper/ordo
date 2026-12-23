<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Gdpr;

use Magento\Framework\App\ResourceConnection;

/**
 * The data-subject "right to erasure" half of Controller\Adminhtml\Gdpr\Erase.php — deletes
 * every row this module holds that is keyed by customer_id (see CustomerDataTableProvider for the
 * full list, including ordo_visitor_event once a visitor's browsing history has been linked to a
 * customer). Deliberately a hard delete, not an anonymize-in-place: every one of these tables is
 * either a short-lived queue/log (notifications, survey prompts, message log) or a derived total
 * (score/tags) that is meaningless without the customer it belongs to, so there is nothing worth
 * keeping in anonymized form. The one exception is what the customer refused (docs/adr/0158).
 *
 * Runs inside a single DB transaction across all tables - a crash or DB error partway through
 * the per-table delete loop used to leave erasure partially applied (some tables scrubbed, others
 * still holding the customer's data) with no way to tell from the result alone, which defeats the
 * point of an erasure request being all-or-nothing.
 */
class CustomerDataEraser
{
    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly CustomerDataTableProvider $tableProvider
    ) {
    }

    /**
     * @return array<string, int> table => rows deleted
     */
    public function erase(int $customerId): array
    {
        $connection = $this->resourceConnection->getConnection();
        $deleted = [];

        $connection->beginTransaction();
        try {
            foreach ($this->tableProvider->getTables() as $table) {
                $where = ['customer_id = ?' => $customerId];
                if (in_array($table, CustomerDataTableProvider::OPT_OUT_TABLES, true)) {
                    $where['consented = ?'] = 1;
                }

                $deleted[$table] = $connection->delete($this->resourceConnection->getTableName($table), $where);
            }
            foreach (array_keys(CustomerDataTableProvider::REFERRAL_EXPORT_COLUMNS) as $column) {
                $deleted[CustomerDataTableProvider::REFERRAL_TABLE] =
                    ($deleted[CustomerDataTableProvider::REFERRAL_TABLE] ?? 0) + $connection->delete(
                        $this->resourceConnection->getTableName(CustomerDataTableProvider::REFERRAL_TABLE),
                        [$column . ' = ?' => $customerId]
                    );
            }
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }

        return $deleted;
    }
}
