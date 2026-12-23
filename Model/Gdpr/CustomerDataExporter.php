<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Gdpr;

use Magento\Framework\App\ResourceConnection;

/**
 * Everything this module holds about one customer, as a plain array ready to be JSON-encoded —
 * Controller\Adminhtml\Gdpr\Export.php's data-subject-access-request response. Read via direct
 * SQL (ResourceConnection::fetchAll()), not the model layer, since this deliberately mirrors the
 * exact row shape stored, not a domain object — same "read-only reporting query" reasoning as
 * this codebase's dashboard/export code elsewhere.
 */
class CustomerDataExporter
{
    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly CustomerDataTableProvider $tableProvider
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function export(int $customerId): array
    {
        $connection = $this->resourceConnection->getConnection();

        $fetch = function (string $table) use ($connection, $customerId): array {
            $select = $connection->select()
                ->from($this->resourceConnection->getTableName($table))
                ->where('customer_id = ?', $customerId);

            return $connection->fetchAll($select);
        };

        $payload = ['customer_id' => $customerId];
        foreach ($this->tableProvider->getExportKeysByTable() as $table => $exportKey) {
            $payload[$exportKey] = $fetch($table);
        }

        $payload['referrals'] = [];
        foreach (CustomerDataTableProvider::REFERRAL_EXPORT_COLUMNS as $column => $exported) {
            $select = $connection->select()
                ->from($this->resourceConnection->getTableName(CustomerDataTableProvider::REFERRAL_TABLE), $exported)
                ->where($column . ' = ?', $customerId);
            $role = $column === 'referred_customer_id' ? 'signed_up_with_a_code' : 'shared_the_code';
            /** @var array<string, string|null> $row */
            foreach ($connection->fetchAll($select) as $row) {
                $payload['referrals'][] = ['role' => $role] + $row;
            }
        }

        return $payload;
    }
}
