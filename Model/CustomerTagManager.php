<?php
declare(strict_types=1);

namespace Ordo\Automation\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Adapter\DuplicateException;
use Magento\Framework\Event\ManagerInterface as EventManagerInterface;
use Ordo\Automation\Api\CustomerTagManagementInterface;

/**
 * Behavioral tagging, the same primitive general-purpose MA platforms build their segmentation
 * on: a customer either has a tag or doesn't, and every
 * trigger/segment in this module reads or writes tags instead of inventing its own ad-hoc flag.
 * Kept intentionally dumb — no rule engine, just add/remove/check — so it stays easy to reason
 * about and easy to extend later (a rule-based auto-tagger is just another cron that calls this).
 *
 * Fires the "ordo_customer_tag_added" Magento event (not a direct CampaignDispatcher call) when
 * a new tag is actually added — CampaignDispatcher's HasTag condition itself depends on this
 * class, so calling it directly here would create a DI cycle. Going through Magento's own event
 * manager, with a thin observer on the other end, breaks the cycle the idiomatic way. Bulk adds
 * (addTagToCustomers(), syncTagForSet()) fire "ordo_customer_tags_added" once per chunk instead,
 * with the chunk's customer_ids (ADR 0136).
 */
class CustomerTagManager implements CustomerTagManagementInterface
{
    /**
     * Customers tagged or untagged per statement in syncTagForSet(): the tagging crons' first run
     * on a large store adds tens of thousands of tags (41,808 in ~8 minutes one INSERT at a time
     * on the 50k-customer test store).
     */
    private const int SYNC_CHUNK_SIZE = 1000;

    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly EventManagerInterface $eventManager
    ) {
    }

    public function addTag(int $customerId, string $tag): void
    {
        if ($this->hasTag($customerId, $tag)) {
            return;
        }

        $connection = $this->connection();
        $connection->insert($this->table(), [
            'customer_id' => $customerId,
            'tag' => $tag,
            'added_at' => date('Y-m-d H:i:s'),
        ]);

        $this->eventManager->dispatch('ordo_customer_tag_added', ['customer_id' => $customerId, 'tag' => $tag]);
    }

    /**
     * Atomic claim-before-act for callers whose tag write guards a side effect (a send, a count)
     * that must never run twice for the same (customer, tag) pair even under two overlapping
     * cron runs. addTag() itself is check-then-insert with no lock - two overlapping runs could
     * both pass hasTag() before either inserts, and the second insert would then throw instead
     * of silently duplicating, because ordo_customer_tag has a real unique (customer_id, tag)
     * constraint (etc/db_schema.xml). This always attempts the insert and relies on that
     * constraint to fail atomically for whichever caller loses the race, catching exactly that
     * failure rather than any other write error.
     *
     * @return bool true if this call is the one that just added the tag (safe to proceed with
     *   whatever the tag guards), false if it was already present - either from a genuine earlier
     *   call, or from another process that claimed it first, concurrently. Either way, the caller
     *   must not run its side effect again.
     */
    public function addTagIfAbsent(int $customerId, string $tag): bool
    {
        $connection = $this->connection();

        try {
            $connection->insert($this->table(), [
                'customer_id' => $customerId,
                'tag' => $tag,
                'added_at' => date('Y-m-d H:i:s'),
            ]);
        } catch (DuplicateException) {
            return false;
        }

        $this->eventManager->dispatch('ordo_customer_tag_added', ['customer_id' => $customerId, 'tag' => $tag]);

        return true;
    }

    /**
     * Batch variant of addTag() - one SELECT to find which of $tags this customer already has,
     * then a single multi-row INSERT for the rest, instead of a hasTag() SELECT plus a possible
     * INSERT per tag (Model\Campaign\Action\AddTag's own loop over a campaign's "tags" param
     * otherwise pays up to two round trips per tag). Still fires "ordo_customer_tag_added" once
     * per genuinely new tag, same as addTag() itself - a listener expecting one event per tag
     * must see the same events it would from N individual addTag() calls, not a single batched
     * one.
     *
     * @param string[] $tags
     */
    public function addTags(int $customerId, array $tags): void
    {
        $tags = array_values(array_unique($tags));
        if ($tags === []) {
            return;
        }

        $connection = $this->connection();
        $table = $this->table();

        $existing = array_map(
            static fn (mixed $tag): string => (string) $tag,
            $connection->fetchCol(
                $connection->select()
                    ->from($table, 'tag')
                    ->where('customer_id = ?', $customerId)
                    ->where('tag IN (?)', $tags)
            )
        );

        $newTags = array_values(array_diff($tags, $existing));
        if ($newTags === []) {
            return;
        }

        $now = date('Y-m-d H:i:s');
        $rows = array_map(
            static fn (string $tag): array => ['customer_id' => $customerId, 'tag' => $tag, 'added_at' => $now],
            $newTags
        );
        $connection->insertMultiple($table, $rows);

        foreach ($newTags as $tag) {
            $this->eventManager->dispatch('ordo_customer_tag_added', ['customer_id' => $customerId, 'tag' => $tag]);
        }
    }

    public function removeTag(int $customerId, string $tag): void
    {
        $connection = $this->connection();
        $connection->delete(
            $this->table(),
            ['customer_id = ?' => $customerId, 'tag = ?' => $tag]
        );
    }

    /**
     * One DELETE for the whole list, not one per tag.
     *
     * @param string[] $tags
     */
    public function removeTags(int $customerId, array $tags): void
    {
        if ($tags === []) {
            return;
        }

        $this->connection()->delete(
            $this->table(),
            ['customer_id = ?' => $customerId, 'tag IN (?)' => $tags]
        );
    }

    public function hasTag(int $customerId, string $tag): bool
    {
        $connection = $this->connection();
        $table = $this->table();

        $count = $connection->fetchOne(
            $connection->select()
                ->from($table, 'COUNT(*)')
                ->where('customer_id = ?', $customerId)
                ->where('tag = ?', $tag)
        );

        return (int) $count > 0;
    }

    /**
     * @return string[]
     */
    public function getTags(int $customerId): array
    {
        $connection = $this->connection();
        $table = $this->table();

        return $connection->fetchCol(
            $connection->select()
                ->from($table, 'tag')
                ->where('customer_id = ?', $customerId)
        );
    }

    /**
     * Batch variant of hasTag() - one query for the whole set instead of one per customer, for
     * crons (TagInactiveCustomers, SendWinBackEmails) that otherwise call hasTag() once per
     * candidate inside a loop that can run to thousands of rows.
     *
     * @param int[] $customerIds
     * @return int[] the subset of $customerIds that already carry $tag
     */
    public function getCustomerIdsWithTagFromSet(array $customerIds, string $tag): array
    {
        if ($customerIds === []) {
            return [];
        }

        $connection = $this->connection();
        $table = $this->table();

        $ids = $connection->fetchCol(
            $connection->select()
                ->from($table, 'customer_id')
                ->where('customer_id IN (?)', $customerIds)
                ->where('tag = ?', $tag)
        );

        return array_map('intval', $ids);
    }

    /**
     * Shared by the nightly "classify the whole customer base against one tag" crons
     * (TagChurnRiskCustomers, TagReorderCycleAtRiskCustomers, TagInactiveCustomers) - add the tag
     * to every customer in $qualifyingIds who doesn't already have it, SYNC_CHUNK_SIZE per INSERT
     * (see addTagToChunk() for how two overlapping runs that both pass the unlocked pre-check
     * below are kept from double-counting), then remove it from
     * anyone currently tagged who is no longer in $qualifyingIds (they've recovered/reordered
     * since the last run).
     *
     * @param int[] $qualifyingIds every customer who should currently carry $tag
     * @return array{tagged: int, untagged: int[]} untagged is the full list of customer ids the
     *   tag was just removed from, not only a count - TagInactiveCustomers' own caller needs
     *   those ids to also clear its second, dependent tag.
     */
    public function syncTagForSet(array $qualifyingIds, string $tag): array
    {
        $tagged = $this->addTagToCustomers($qualifyingIds, $tag);

        // A flipped lookup set, not in_array() inside the loop below - in_array() against a
        // plain array is O(n) per check, so checking every previously-tagged customer against it
        // would be effectively O(n*m) (n = previously tagged, m = still qualifying), which gets
        // real after a large batch moves most of the tagged population out of the set at once.
        $stillQualifyingLookup = array_flip($qualifyingIds);
        $untagged = [];
        foreach ($this->getCustomerIdsWithTag($tag) as $customerId) {
            if (!isset($stillQualifyingLookup[$customerId])) {
                $untagged[] = $customerId;
            }
        }
        $this->removeTagFromCustomers($untagged, $tag);

        return ['tagged' => $tagged, 'untagged' => $untagged];
    }

    /**
     * Adds $tag to every customer in $customerIds who doesn't carry it yet, SYNC_CHUNK_SIZE per
     * INSERT, firing ordo_customer_tags_added once per chunk added - the add-only half of
     * syncTagForSet(), for tags that are never taken away (TagLoyaltyMilestones).
     *
     * @param int[] $customerIds
     * @param bool $announce false tags them without the events, so no campaign starts
     * @return int how many customers were tagged by this call
     */
    public function addTagToCustomers(array $customerIds, string $tag, bool $announce = true): int
    {
        // One query for the whole batch instead of one hasTag() call per candidate.
        $alreadyTagged = array_flip($this->getCustomerIdsWithTagFromSet($customerIds, $tag));
        $toTag = array_filter(
            $customerIds,
            static fn (int $customerId): bool => !isset($alreadyTagged[$customerId])
        );

        $tagged = 0;
        foreach (array_chunk($toTag, self::SYNC_CHUNK_SIZE) as $chunk) {
            $tagged += $this->addTagToChunk($chunk, $tag, $announce);
        }

        return $tagged;
    }

    /**
     * Removes $tag from every customer in $customerIds, one DELETE per SYNC_CHUNK_SIZE customers.
     *
     * @param int[] $customerIds
     */
    private function removeTagFromCustomers(array $customerIds, string $tag): void
    {
        foreach (array_chunk($customerIds, self::SYNC_CHUNK_SIZE) as $chunk) {
            $this->connection()->delete(
                $this->table(),
                ['tag = ?' => $tag, 'customer_id IN (?)' => $chunk]
            );
        }
    }

    /**
     * One multi-row INSERT for the chunk, then one ordo_customer_tags_added event for the whole
     * chunk (see ADR 0136). The statement is all-or-nothing: if an overlapping
     * run tagged one of these customers in the meantime (unique customer_id + tag), nothing from
     * it is kept and the chunk falls back to addTagIfAbsent() per customer, which claims exactly
     * the ones still untagged - so no customer is counted or announced twice.
     *
     * @param int[] $chunk customers that did not carry $tag at the pre-check
     * @return int how many customers this call tagged
     */
    private function addTagToChunk(array $chunk, string $tag, bool $announce): int
    {
        $addedAt = date('Y-m-d H:i:s');
        try {
            $this->connection()->insertArray(
                $this->table(),
                ['customer_id', 'tag', 'added_at'],
                array_map(static fn (int $customerId): array => [$customerId, $tag, $addedAt], $chunk)
            );
        } catch (DuplicateException) {
            $tagged = 0;
            foreach ($chunk as $customerId) {
                if ($this->addTagIfAbsent($customerId, $tag)) {
                    $tagged++;
                }
            }

            return $tagged;
        }

        if (!$announce) {
            return count($chunk);
        }

        // One event for the whole chunk, not ordo_customer_tag_added per customer: its observer
        // publishes a queue message per event, ~11 ms each - ~9 minutes for 50k customers.
        $this->eventManager->dispatch('ordo_customer_tags_added', ['customer_ids' => $chunk, 'tag' => $tag]);

        return count($chunk);
    }

    /**
     * Distinct existing tag values matching a search term - backs the admin autocomplete
     * (Controller\Adminhtml\TagSearch) for the Has Tag / Visitor Has Tag / add_tag fields, so a
     * merchant picks from real values instead of retyping one that already exists with a typo.
     * Intentionally does not also search ordo_visitor_tag - Visitor Has Tag's own suggestions
     * come from the same customer-tag vocabulary a merchant already uses everywhere else (tags
     * added by Visitor Has Tag-adjacent crons/actions overwhelmingly end up as customer tags too
     * once a visitor converts), and a merged query would need a second table scan for a dataset
     * this module's own tagging crons never actually keep disjoint in practice.
     *
     * @return string[]
     */
    public function searchTags(string $term, int $limit = 20): array
    {
        if ($term === '') {
            return [];
        }

        $connection = $this->connection();
        $table = $this->table();

        // distinct() is called as its own statement, not chained - 'DISTINCT tag' as a bare
        // column string gets backtick-quoted as a literal identifier ("DISTINCT"."tag") instead
        // of being parsed as SQL, producing a real "column not found" error (confirmed against a
        // real database, not just a lint concern) - same reasoning as having()'s own comment in
        // getCustomerIdsWithAllTags() below for why it isn't chained either.
        $select = $connection->select()
            ->from($table, 'tag')
            ->where('tag LIKE ?', '%' . $term . '%')
            ->order('tag ASC')
            ->limit($limit);
        $select->distinct();

        return $connection->fetchCol($select);
    }

    /**
     * All customers currently carrying a given tag — the basic building block for targeting
     * a campaign at a segment ("send this to everyone tagged 'vip'").
     *
     * @return int[]
     */
    public function getCustomerIdsWithTag(string $tag): array
    {
        $connection = $this->connection();
        $table = $this->table();
        $customerTable = $this->resourceConnection->getTableName('customer_entity');

        // ordo_customer_tag has no FK to customer_entity (same small-table design as
        // ordo_customer_score — see CustomerScoreManager::getCustomerIdsWithScoreAtLeast()'s
        // identical fix), so a deleted customer's tag row would otherwise still count as a
        // match here.
        $ids = $connection->fetchCol(
            $connection->select()
                ->from(['t' => $table], 'customer_id')
                ->join(['c' => $customerTable], 't.customer_id = c.entity_id', [])
                ->where('t.tag = ?', $tag)
        );

        return array_map('intval', $ids);
    }

    /**
     * Has at least one of the given tags - the "any" match mode for HasTag.
     *
     * @param string[] $tags
     */
    public function hasAnyTag(int $customerId, array $tags): bool
    {
        if ($tags === []) {
            return false;
        }

        $connection = $this->connection();
        $table = $this->table();

        $count = $connection->fetchOne(
            $connection->select()
                ->from($table, 'COUNT(*)')
                ->where('customer_id = ?', $customerId)
                ->where('tag IN (?)', $tags)
        );

        return (int) $count > 0;
    }

    /**
     * Has every one of the given tags - the "all" match mode for HasTag.
     *
     * @param string[] $tags
     */
    public function hasAllTags(int $customerId, array $tags): bool
    {
        if ($tags === []) {
            return false;
        }

        $connection = $this->connection();
        $table = $this->table();

        $matched = (int) $connection->fetchOne(
            $connection->select()
                ->from($table, 'COUNT(DISTINCT tag)')
                ->where('customer_id = ?', $customerId)
                ->where('tag IN (?)', $tags)
        );

        return $matched >= count(array_unique($tags));
    }

    /**
     * Set-level counterpart of hasAnyTag() - every customer carrying at least one of the given
     * tags, for HasTag::resolveCustomerIds() (BulkResolvableConditionInterface).
     *
     * @param string[] $tags
     * @return int[]
     */
    public function getCustomerIdsWithAnyTag(array $tags): array
    {
        if ($tags === []) {
            return [];
        }

        $connection = $this->connection();
        $table = $this->table();
        $customerTable = $this->resourceConnection->getTableName('customer_entity');

        // distinct() as its own statement - see searchTags()'s own comment on why a bare
        // "DISTINCT column" string in from()'s column argument is a real SQL error, not chained
        // here for the same reason having() isn't chained in getCustomerIdsWithAllTags() below.
        $select = $connection->select()
            ->from(['t' => $table], 'customer_id')
            ->join(['c' => $customerTable], 't.customer_id = c.entity_id', [])
            ->where('t.tag IN (?)', $tags);
        $select->distinct();

        $ids = $connection->fetchCol($select);

        return array_map('intval', $ids);
    }

    /**
     * Set-level counterpart of hasAllTags() - every customer carrying every one of the given
     * tags, for HasTag::resolveCustomerIds() (BulkResolvableConditionInterface).
     *
     * @param string[] $tags
     * @return int[]
     */
    public function getCustomerIdsWithAllTags(array $tags): array
    {
        if ($tags === []) {
            return [];
        }

        $connection = $this->connection();
        $table = $this->table();
        $customerTable = $this->resourceConnection->getTableName('customer_entity');

        // having() is called as its own statement, not chained - Magento's Select overrides
        // where()/group()/join() to return self (Select), but inherits having() unchanged from
        // Zend_Db_Select, so chaining it would narrow $select's own static type to the parent
        // class and break fetchCol()'s Select|string parameter type.
        $select = $connection->select()
            ->from(['t' => $table], 'customer_id')
            ->join(['c' => $customerTable], 't.customer_id = c.entity_id', [])
            ->where('t.tag IN (?)', $tags)
            ->group('t.customer_id');
        $select->having('COUNT(DISTINCT t.tag) >= ?', count(array_unique($tags)));

        return array_map('intval', $connection->fetchCol($select));
    }

    private function connection(): AdapterInterface
    {
        return $this->resourceConnection->getConnection();
    }

    private function table(): string
    {
        return $this->resourceConnection->getTableName('ordo_customer_tag');
    }
}
