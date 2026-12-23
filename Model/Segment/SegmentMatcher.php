<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Segment;

use Ordo\Automation\Model\Condition\ConditionGroupEvaluator;
use Ordo\Automation\Model\ResourceModel\Segment as SegmentResource;
use Ordo\Automation\Model\ResourceModel\Segment\Condition\CollectionFactory as SegmentConditionCollectionFactory;
use Ordo\Automation\Model\Segment;
use Ordo\Automation\Model\SegmentCondition;
use Ordo\Automation\Model\SegmentFactory;

/**
 * Evaluates a saved segment's conditions against a customer, reusing the exact same
 * ConditionPool/fail-closed rules CampaignDispatcher uses for a campaign's own conditions (see
 * CampaignDispatcher::conditionsSatisfied) — a segment IS just a named, reusable set of campaign
 * conditions, so it should behave identically. Combines them with AND or OR depending on the
 * segment's own condition_logic (Model\Segment::getConditionLogic()) — historically always AND,
 * "any" (OR) is the newer option (see ordo_segment_form.xml's ALL/ANY toggle).
 *
 * Conditions can nest: a row whose type is the reserved 'group' pseudo-type holds, instead of a
 * real ConditionPool condition, its own {"logic": "all"|"any", "conditions": [...]} — arbitrarily
 * deep, since a nested group's own "conditions" entries can themselves be further groups. This
 * reuses the existing ordo_segment_condition table/params column as-is (no schema change) rather
 * than a parent/child group table: 'group' is deliberately NOT registered in ConditionPool, so it
 * can't be selected via the admin Type dropdown yet — this is a data-model capability ahead of
 * its own UI (see ROADMAP.md), reachable today only by writing the row directly (API/DB), not a
 * half-finished escape hatch back to hand-written JSON.
 *
 * A disabled segment never matches anyone either: "Enabled" off means the segment is switched off,
 * not that its conditions are ignored. See isSegmentEnabled() for the exclusion side.
 *
 * A segment limited to some websites only matches customers of those websites, the same as
 * SegmentMemberResolver::filterByWebsite(); a segment without websites covers all of them.
 *
 * A segment with zero conditions never matches anyone regardless of condition_logic — an empty
 * AND is vacuously true and an empty OR is vacuously false in boolean logic, but "matches every
 * customer" is almost certainly not what an admin who forgot to add conditions to a new segment
 * intended, so this deliberately fails closed instead either way. Same for an empty nested group.
 */
class SegmentMatcher
{
    public function __construct(
        private readonly SegmentConditionCollectionFactory $segmentConditionCollectionFactory,
        private readonly ConditionGroupEvaluator $conditionGroupEvaluator,
        private readonly SegmentFactory $segmentFactory,
        private readonly SegmentResource $segmentResource
    ) {
    }

    /**
     * @param int[] $visitedSegmentIds segment IDs already being evaluated in this call chain —
     *  threaded through via the '_in_segment_visited' context key so a nested in_segment
     *  condition (Model\Campaign\Condition\InSegment) can guard against cycles (segment A
     *  references B references A) the same way Model\Segment\SegmentMemberResolver does for its
     *  set-level resolve. Without this, a cyclic segment graph recurses until the call stack
     *  overflows instead of failing closed.
     */
    public function isCustomerInSegment(int $segmentId, int $customerId, array $visitedSegmentIds = []): bool
    {
        if (in_array($segmentId, $visitedSegmentIds, true)) {
            return false;
        }

        $visitedSegmentIds[] = $segmentId;

        $conditions = $this->segmentConditionCollectionFactory->create();
        $conditions->addSegmentFilter($segmentId);

        // Build the specs straight from the loaded rows and test emptiness on them - a
        // getSize() check up front would run its own COUNT query on top of the SELECT the loop
        // runs anyway, on every in_segment/not_in_segment evaluation (nested segments included).
        $specs = [];
        /** @var SegmentCondition $conditionRow */
        foreach ($conditions as $conditionRow) {
            $specs[] = [
                'type' => $conditionRow->getType(),
                'params' => $conditionRow->getParams(),
            ];
        }

        if ($specs === []) {
            return false;
        }

        $context = ['customer_id' => $customerId, '_in_segment_visited' => $visitedSegmentIds];

        $segment = $this->loadSegment($segmentId);
        if (!$segment->isEnabled()) {
            return false;
        }

        $websiteIds = $segment->getLoadedWebsiteIds();
        if ($websiteIds !== [] && !$this->segmentResource->isCustomerOnWebsites($customerId, $websiteIds)) {
            return false;
        }

        return $this->conditionGroupEvaluator->evaluate(
            $specs,
            $segment->getConditionLogic(),
            $context,
            'segment condition'
        );
    }

    /**
     * For the "not in segment" side: a disabled (or deleted) segment can't be used to exclude
     * anyone either, so the caller fails closed instead of negating "matches nobody" into
     * "everyone" - the same as NotInSegment already does for a segment cycle.
     */
    public function isSegmentEnabled(int $segmentId): bool
    {
        return $this->loadSegment($segmentId)->isEnabled();
    }

    private function loadSegment(int $segmentId): Segment
    {
        $segment = $this->segmentFactory->create();
        $this->segmentResource->load($segment, $segmentId);

        return $segment;
    }
}
