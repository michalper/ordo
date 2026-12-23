<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Campaign\Condition;

use Ordo\Automation\Api\Campaign\BulkResolvableConditionInterface;
use Ordo\Automation\Api\Campaign\ConditionInterface;
use Ordo\Automation\Model\Campaign\OptionSourceFlattener;
use Ordo\Automation\Model\Config\Source\SegmentOptions;
use Ordo\Automation\Model\Segment\SegmentMemberStore;

/**
 * Params: {"segment_id": "3"}. Context must include "customer_id". Reads the members stored at the
 * segment's last count, one row by primary key, where InSegment checks every condition of the segment
 * again. A segment that is switched off or not counted since its last change has no list, so nobody
 * is on it.
 *
 * For campaigns only: a segment built on another segment's old list would be out of date twice.
 */
class OnSegmentList implements ConditionInterface, BulkResolvableConditionInterface
{
    public function __construct(
        private readonly SegmentMemberStore $memberStore,
        private readonly SegmentOptions $segmentOptions
    ) {
    }

    public function isSatisfied(array $context, array $params): bool
    {
        $customerId = $context['customer_id'] ?? null;
        $segmentId = $params['segment_id'] ?? null;

        // SegmentMatcher sets this key while it checks the conditions of a segment.
        if (isset($context['_in_segment_visited']) || !is_numeric($customerId) || !is_numeric($segmentId)) {
            return false;
        }

        return $this->memberStore->isOnList((int) $segmentId, (int) $customerId);
    }

    public function resolveCustomerIds(array $params): array
    {
        return [];
    }

    public function getParamFields(): array
    {
        return [
            [
                'name' => 'segment_id',
                'label' => (string) __('Segment'),
                'options' => OptionSourceFlattener::toMap($this->segmentOptions),
                'notice' => (string) __(
                    'Checks the list from the last count of the segment, so nothing is calculated again.'
                    . ' Changes since that count are not visible yet.'
                ),
            ],
        ];
    }
}
