<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Condition;

/**
 * Turns one admin-posted 'group' condition row into the {logic, conditions} params blob
 * GroupWalker evaluates. Shared by the segment form (Model\Segment\SegmentSaveProcessor) and the
 * campaign Flow editor (Model\Campaign\CampaignSaveProcessor) - both post the same row shape:
 * group_logic ('all'|'any') plus group_conditions_json, a JSON array of {type, params} items or,
 * for a nested group, {type: 'group', group_logic, group_conditions_json}.
 *
 * The posted JSON is re-validated and re-serialized here, not trusted verbatim, so a hand-crafted
 * or tampered POST can't smuggle more than MAX_CONDITIONS_PER_LIST items per list, or a non-array
 * shape, into a saved row. Nesting is arbitrarily deep - see
 * docs/adr/0095-arbitrarily-deep-condition-groups.md.
 */
class GroupRowNormalizer
{
    /**
     * Applies to a top-level conditions list and to every group's own nested list, at any depth.
     */
    public const int MAX_CONDITIONS_PER_LIST = 10;

    /**
     * @param array<string, mixed> $row
     */
    // phpcs:ignore Magento2.Functions.StaticFunction -- pure value normalizer, nothing to intercept
    public static function toParamsJson(array $row): string
    {
        return json_encode(self::buildGroupConditions($row)) ?: '{}';
    }

    /**
     * @param array<string, mixed> $row
     * @return array{logic: string, conditions: array<int, array<string, mixed>>}
     */
    // phpcs:ignore Magento2.Functions.StaticFunction -- pure value normalizer, nothing to intercept
    public static function buildGroupConditions(array $row): array
    {
        $logic = ($row['group_logic'] ?? 'all') === 'any' ? 'any' : 'all';

        $rawConditions = $row['group_conditions_json'] ?? '';
        $decoded = is_string($rawConditions) ? json_decode($rawConditions, true) : null;
        $nestedRows = is_array($decoded) ? $decoded : [];

        $conditions = [];
        foreach (array_slice($nestedRows, 0, self::MAX_CONDITIONS_PER_LIST) as $nestedRow) {
            if (!is_array($nestedRow) || empty($nestedRow['type']) || !is_string($nestedRow['type'])) {
                continue;
            }

            if ($nestedRow['type'] === 'group') {
                // json_decode(..., true)'s own return type is too loose for PHPStan to carry the
                // is_array($nestedRow) check above into "array<string, mixed>" - the recursive
                // call re-validates every key it reads (both via ?? with a safe default), so this
                // is a type-level assertion only, not a new runtime assumption.
                /** @var array<string, mixed> $nestedRow */
                $conditions[] = [
                    'type' => 'group',
                    'params' => self::buildGroupConditions($nestedRow),
                ];
                continue;
            }

            $params = $nestedRow['params'] ?? [];
            $conditions[] = [
                'type' => $nestedRow['type'],
                'params' => is_array($params) && $params !== [] ? $params : new \stdClass(),
            ];
        }

        return ['logic' => $logic, 'conditions' => $conditions];
    }

    /**
     * The inverse of buildGroupConditions(): turns a saved group's params ({logic, conditions})
     * back into the posted row shape (group_logic plus group_conditions_json, a plain JSON array
     * of {type, params}, or {type: 'group', group_logic, group_conditions_json} for a nested
     * group). The segment form loads its group rows through this, and a campaign's plain
     * "Save Campaign" - which posts back only the row's saved params_json - is turned back into
     * a postable row through it too. Recurses so an arbitrarily deep saved tree survives.
     *
     * @param array<mixed> $groupParams
     * @return array{type: string, group_logic: string, group_conditions_json: string}
     */
    // phpcs:ignore Magento2.Functions.StaticFunction -- pure value normalizer, nothing to intercept
    public static function savedParamsToRow(array $groupParams): array
    {
        $logic = ($groupParams['logic'] ?? 'all') === 'any' ? 'any' : 'all';
        $nested = $groupParams['conditions'] ?? [];

        $nestedConditions = [];
        if (is_array($nested)) {
            foreach ($nested as $item) {
                if (!is_array($item) || !isset($item['type']) || !is_string($item['type'])) {
                    continue;
                }

                if ($item['type'] === 'group') {
                    $nestedConditions[] = self::savedParamsToRow(
                        is_array($item['params'] ?? null) ? $item['params'] : []
                    );
                    continue;
                }

                $params = is_array($item['params'] ?? null) ? $item['params'] : new \stdClass();
                $nestedConditions[] = ['type' => $item['type'], 'params' => $params];
            }
        }

        return [
            'type' => 'group',
            'group_logic' => $logic,
            'group_conditions_json' => json_encode($nestedConditions) ?: '[]',
        ];
    }
}
