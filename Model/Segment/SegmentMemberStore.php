<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Segment;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;

/**
 * Stored segment membership (ordo_segment_member): who matched each segment at its last
 * audience-size recount. SegmentAudienceSizeRecalculator writes it in the same pass that counts
 * the segment, so the RFM grid, Segment Overlap, the segment customers REST call and
 * segment_blast campaigns read rows here instead of resolving the segment conditions themselves.
 *
 * A segment's rows are only valid while ordo_segment.members_computed_at is set: saving the
 * segment clears it (Model\Segment\SegmentSaveProcessor), and every read below treats a null
 * timestamp as "no membership stored yet". See docs/adr/0117.
 */
class SegmentMemberStore
{
    /**
     * Rows inserted or deleted per statement when a recount rewrites a segment's membership.
     */
    public const int WRITE_CHUNK_SIZE = 1000;

    private const string MEMBER_TABLE = 'ordo_segment_member';
    private const string SEGMENT_TABLE = 'ordo_segment';

    public function __construct(
        private readonly ResourceConnection $resourceConnection
    ) {
    }

    /**
     * Makes the stored membership equal $customerIds: inserts the new members and deletes the
     * ones that left, in chunks, then stamps members_computed_at. Rows that did not change are
     * not touched, so an hourly recount of a stable segment writes almost nothing.
     *
     * @param int[] $customerIds
     * @return array{joined: int[], left: int[]}
     */
    public function replace(int $segmentId, array $customerIds, string $computedAt): array
    {
        $connection = $this->resourceConnection->getConnection();
        $memberTable = $this->resourceConnection->getTableName(self::MEMBER_TABLE);

        $wanted = array_fill_keys($this->toIds($customerIds), true);
        $stored = array_fill_keys($this->fetchCustomerIds($segmentId), true);

        $toInsert = array_keys(array_diff_key($wanted, $stored));
        $toDelete = array_keys(array_diff_key($stored, $wanted));

        foreach (array_chunk($toInsert, self::WRITE_CHUNK_SIZE) as $chunk) {
            // Inserted from customer_entity rather than as literal rows: a customer deleted
            // between the resolve and this insert is simply not there, instead of failing the
            // foreign key and with it the whole recount. IGNORE covers a concurrent writer.
            $connection->query($connection->insertFromSelect(
                $connection->select()
                    ->from(
                        $this->resourceConnection->getTableName('customer_entity'),
                        [new \Zend_Db_Expr((string) $segmentId), 'entity_id']
                    )
                    ->where('entity_id IN (?)', $chunk),
                $memberTable,
                ['segment_id', 'customer_id'],
                AdapterInterface::INSERT_IGNORE
            ));
        }

        foreach (array_chunk($toDelete, self::WRITE_CHUNK_SIZE) as $chunk) {
            $connection->delete($memberTable, [
                'segment_id = ?' => $segmentId,
                'customer_id IN (?)' => $chunk,
            ]);
        }

        $connection->update(
            $this->resourceConnection->getTableName(self::SEGMENT_TABLE),
            ['members_computed_at' => $computedAt],
            ['entity_id = ?' => $segmentId]
        );

        return ['joined' => $toInsert, 'left' => $toDelete];
    }

    /**
     * @return string|null when the stored membership was written, or null if there is none for
     *   the segment's current definition (or no such segment).
     */
    public function getComputedAt(int $segmentId): ?string
    {
        $connection = $this->resourceConnection->getConnection();
        $computedAt = $connection->fetchOne(
            $connection->select()
                ->from($this->resourceConnection->getTableName(self::SEGMENT_TABLE), ['members_computed_at'])
                ->where('entity_id = ?', $segmentId)
        );

        return $computedAt ?: null;
    }

    /**
     * Whether the customer was in the segment at its last count. Nobody is while the segment is switched
     * off or has no list for its current definition.
     */
    public function isOnList(int $segmentId, int $customerId): bool
    {
        $connection = $this->resourceConnection->getConnection();

        return (bool) $connection->fetchOne(
            $connection->select()
                ->from(['m' => $this->resourceConnection->getTableName(self::MEMBER_TABLE)], ['segment_id'])
                ->join(
                    ['s' => $this->resourceConnection->getTableName(self::SEGMENT_TABLE)],
                    's.entity_id = m.segment_id',
                    []
                )
                ->where('m.segment_id = ?', $segmentId)
                ->where('m.customer_id = ?', $customerId)
                ->where('s.enabled = ?', 1)
                ->where('s.members_computed_at IS NOT NULL')
        );
    }

    /**
     * Every stored member, ascending (primary key range scan).
     *
     * @return int[]
     */
    public function fetchCustomerIds(int $segmentId): array
    {
        $connection = $this->resourceConnection->getConnection();

        return $this->toIds($connection->fetchCol(
            $connection->select()
                ->from($this->resourceConnection->getTableName(self::MEMBER_TABLE), ['customer_id'])
                ->where('segment_id = ?', $segmentId)
                ->order('customer_id ASC')
        ));
    }

    /**
     * One page of stored members, ascending by customer id.
     *
     * @return int[]
     */
    public function fetchCustomerIdsPage(int $segmentId, int $pageSize, int $currentPage): array
    {
        $connection = $this->resourceConnection->getConnection();

        return $this->toIds($connection->fetchCol(
            $connection->select()
                ->from($this->resourceConnection->getTableName(self::MEMBER_TABLE), ['customer_id'])
                ->where('segment_id = ?', $segmentId)
                ->order('customer_id ASC')
                ->limitPage($currentPage, $pageSize)
        ));
    }

    public function countMembers(int $segmentId): int
    {
        $connection = $this->resourceConnection->getConnection();

        return (int) $connection->fetchOne(
            $connection->select()
                ->from($this->resourceConnection->getTableName(self::MEMBER_TABLE), [new \Zend_Db_Expr('COUNT(*)')])
                ->where('segment_id = ?', $segmentId)
        );
    }

    /**
     * Customers stored as members of both segments - one primary key lookup per member of A.
     */
    public function countSharedMembers(int $segmentIdA, int $segmentIdB): int
    {
        $connection = $this->resourceConnection->getConnection();
        $memberTable = $this->resourceConnection->getTableName(self::MEMBER_TABLE);

        return (int) $connection->fetchOne(
            $connection->select()
                ->from(['a' => $memberTable], [new \Zend_Db_Expr('COUNT(*)')])
                ->join(
                    ['b' => $memberTable],
                    $connection->quoteInto('b.segment_id = ? AND b.customer_id = a.customer_id', $segmentIdB),
                    []
                )
                ->where('a.segment_id = ?', $segmentIdA)
        );
    }

    /**
     * Names of the enabled segments each of these customers is a stored member of, in segment id
     * order. Segments without stored membership for their current definition are left out.
     *
     * @param int[] $customerIds
     * @return array<int, string[]> customer id => segment names
     */
    public function fetchEnabledSegmentNamesByCustomer(array $customerIds): array
    {
        if ($customerIds === []) {
            return [];
        }

        $connection = $this->resourceConnection->getConnection();
        $rows = $connection->fetchAll(
            $connection->select()
                ->from(['m' => $this->resourceConnection->getTableName(self::MEMBER_TABLE)], ['customer_id'])
                ->join(
                    ['s' => $this->resourceConnection->getTableName(self::SEGMENT_TABLE)],
                    's.entity_id = m.segment_id',
                    ['name']
                )
                ->where('m.customer_id IN (?)', $this->toIds($customerIds))
                ->where('s.enabled = ?', 1)
                ->where('s.members_computed_at IS NOT NULL')
                ->order(['s.entity_id ASC'])
        );

        $names = [];
        foreach ($rows as $row) {
            $customerId = is_array($row) ? ($row['customer_id'] ?? null) : null;
            $name = is_array($row) ? ($row['name'] ?? null) : null;
            if (is_numeric($customerId) && is_string($name)) {
                $names[(int) $customerId][] = $name;
            }
        }

        return $names;
    }

    /**
     * @param array<mixed> $values
     * @return int[]
     */
    private function toIds(array $values): array
    {
        $ids = [];
        foreach ($values as $value) {
            if (is_numeric($value)) {
                $ids[] = (int) $value;
            }
        }

        return $ids;
    }
}
