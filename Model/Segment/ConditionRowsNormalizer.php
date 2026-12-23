<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Segment;

use Ordo\Automation\Model\Campaign\ConditionPool;
use Ordo\Automation\Model\Campaign\ParamFieldsNormalizer;
use Ordo\Automation\Model\Condition\GroupRowNormalizer;

/**
 * Turns the condition rows the segment form posts into what is stored in ordo_segment_condition, so
 * that saving a segment (SegmentSaveProcessor) and counting one that isn't saved yet
 * (SegmentCountPreview) can't read the same form differently.
 */
class ConditionRowsNormalizer
{
    public function __construct(
        private readonly ConditionPool $conditionPool
    ) {
    }

    /**
     * Rows past the limit of one list are dropped, the same as inside a group. The form's editor
     * stops at the same number.
     *
     * @param array<mixed> $rows
     * @return array<int, array{type: string, params: string}>
     */
    public function normalize(array $rows): array
    {
        $conditions = [];
        foreach (array_slice($rows, 0, GroupRowNormalizer::MAX_CONDITIONS_PER_LIST) as $row) {
            $type = is_array($row) ? ($row['type'] ?? null) : null;
            if (!is_array($row) || !is_string($type) || $type === '') {
                continue;
            }

            /** @var array<string, mixed> $row */
            $conditions[] = [
                'type' => $type,
                'params' => $type === 'group'
                    ? GroupRowNormalizer::toParamsJson($row)
                    : ParamFieldsNormalizer::normalizeRowParams(
                        $row,
                        $this->conditionPool->get($type)?->getParamFields() ?? []
                    ),
            ];
        }

        return $conditions;
    }
}
