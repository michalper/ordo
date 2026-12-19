<?php
declare(strict_types=1);

namespace Ordo\Automation\Model;

use Magento\Framework\App\ResourceConnection;

/**
 * "Given a list of customer ids, give me just their email addresses" - read straight from
 * customer_entity, a chunk of ids at a time, for callers that need nothing but the email.
 * CustomerMapBuilder builds full customer data models (every attribute, plus each customer's
 * addresses - at least one extra query per customer), which is far too heavy when the caller
 * only reads getEmail() for a whole segment (Cron\SyncAdAudiences).
 */
class CustomerEmailLookup
{
    public const int CHUNK_SIZE = 1000;

    public function __construct(
        private readonly ResourceConnection $resourceConnection
    ) {
    }

    /**
     * Ids with no customer_entity row (deleted customers) are simply absent from the result.
     *
     * @param int[] $customerIds
     * @return array<int, string> email keyed by customer id, in ascending customer id order
     */
    public function getEmails(array $customerIds): array
    {
        $customerIds = array_unique($customerIds);
        sort($customerIds);

        $connection = $this->resourceConnection->getConnection();
        $table = $this->resourceConnection->getTableName('customer_entity');

        $emails = [];
        foreach (array_chunk($customerIds, self::CHUNK_SIZE) as $chunk) {
            /** @var array<int, string|null> $rows */
            $rows = $connection->fetchPairs(
                $connection->select()
                    ->from($table, ['entity_id', 'email'])
                    ->where('entity_id IN (?)', $chunk)
                    ->order('entity_id ASC')
            );
            foreach ($rows as $customerId => $email) {
                $emails[$customerId] = (string) $email;
            }
        }

        return $emails;
    }
}
