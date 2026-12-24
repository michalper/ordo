<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Segment;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;
use Ordo\Automation\Model\SalesRule\Condition\CustomerSegment;

/**
 * Where a segment is used: campaigns, other segments, ad audiences and cart price rules. All but
 * ad audiences keep the segment id inside JSON, so no foreign key protects them - see
 * docs/adr/0164.
 */
class SegmentUsage
{
    private const string PARAM = 'segment_id';

    public function __construct(private readonly ResourceConnection $resourceConnection)
    {
    }

    /**
     * @return string[] e.g. ['campaign "Win back"', 'cart price rule "VIP -10%"'], empty when unused
     */
    public function describe(int $segmentId): array
    {
        return array_merge(
            array_map(
                static fn (string $name): string => (string) __('campaign "%1"', $name),
                $this->campaignNames($segmentId)
            ),
            array_map(
                static fn (string $name): string => (string) __('segment "%1"', $name),
                $this->segmentNames($segmentId)
            ),
            array_map(
                static fn (string $name): string => (string) __('ad audience "%1"', $name),
                $this->adAudienceNames($segmentId)
            ),
            array_map(
                static fn (string $name): string => (string) __('cart price rule "%1"', $name),
                $this->cartPriceRuleNames($segmentId)
            )
        );
    }

    /**
     * @return string[]
     */
    private function campaignNames(int $segmentId): array
    {
        $names = [];
        foreach (['ordo_campaign_trigger', 'ordo_campaign_condition', 'ordo_campaign_action'] as $table) {
            $select = $this->paramsSelect($table, 'ordo_campaign', 'campaign_id');
            $names += $this->namesOfMatching($select, fn (array $params): bool => $this->hasParam($params, $segmentId));
        }

        return array_values($names);
    }

    /**
     * @return string[]
     */
    private function segmentNames(int $segmentId): array
    {
        $select = $this->paramsSelect('ordo_segment_condition', 'ordo_segment', 'segment_id')
            ->where('owner.entity_id != ?', $segmentId);

        return array_values(
            $this->namesOfMatching($select, fn (array $params): bool => $this->hasParam($params, $segmentId))
        );
    }

    /**
     * @return string[]
     */
    private function adAudienceNames(int $segmentId): array
    {
        $connection = $this->resourceConnection->getConnection();

        return array_filter($connection->fetchCol(
            $connection->select()
                ->from($this->resourceConnection->getTableName('ordo_ad_audience'), ['name'])
                ->where('segment_id = ?', $segmentId)
                ->order('entity_id')
        ), is_string(...));
    }

    /**
     * @return string[]
     */
    private function cartPriceRuleNames(int $segmentId): array
    {
        $connection = $this->resourceConnection->getConnection();
        $select = $connection->select()
            ->from(
                $this->resourceConnection->getTableName('salesrule'),
                ['id' => 'rule_id', 'name', 'params' => 'conditions_serialized']
            )
            ->where('conditions_serialized LIKE ?', '%"' . CustomerSegment::ATTRIBUTE . '"%')
            ->order('rule_id');

        return array_values(
            $this->namesOfMatching($select, fn (array $rule): bool => $this->ruleUses($rule, $segmentId))
        );
    }

    private function paramsSelect(string $table, string $ownerTable, string $ownerColumn): Select
    {
        return $this->resourceConnection->getConnection()->select()
            ->from(['part' => $this->resourceConnection->getTableName($table)], ['params'])
            ->join(
                ['owner' => $this->resourceConnection->getTableName($ownerTable)],
                'owner.entity_id = part.' . $ownerColumn,
                ['id' => 'entity_id', 'name']
            )
            ->where('part.params LIKE ?', '%"' . self::PARAM . '"%')
            ->order('owner.entity_id');
    }

    /**
     * @param callable(array<mixed>): bool $matches
     * @return array<int, string> names by the owner's id, so an owner is listed once
     */
    private function namesOfMatching(Select $select, callable $matches): array
    {
        $names = [];
        /** @var array{id: int|string, name: string, params: string} $row */
        foreach ($this->resourceConnection->getConnection()->fetchAll($select) as $row) {
            $params = json_decode($row['params'], true);
            if (is_array($params) && $matches($params)) {
                $names[(int) $row['id']] = $row['name'];
            }
        }

        return $names;
    }

    /**
     * Looks inside condition groups too, however deep they are.
     *
     * @param array<mixed> $params
     */
    private function hasParam(array $params, int $segmentId): bool
    {
        foreach ($params as $key => $value) {
            if (is_array($value) ? $this->hasParam($value, $segmentId) : $key === self::PARAM && $this->isId($value, $segmentId)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<mixed> $condition
     */
    private function ruleUses(array $condition, int $segmentId): bool
    {
        if (($condition['attribute'] ?? null) === CustomerSegment::ATTRIBUTE
            && $this->isId($condition['value'] ?? null, $segmentId)
        ) {
            return true;
        }

        foreach ((array) ($condition['conditions'] ?? []) as $child) {
            if (is_array($child) && $this->ruleUses($child, $segmentId)) {
                return true;
            }
        }

        return false;
    }

    private function isId(mixed $value, int $segmentId): bool
    {
        return is_numeric($value) && (int) $value === $segmentId;
    }
}
