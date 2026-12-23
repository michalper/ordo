<?php
declare(strict_types=1);

namespace Ordo\Automation\Plugin\Customer;

use Magento\Customer\Model\ResourceModel\Grid\Collection;

/**
 * Answers the "Ordo Segment" filter this module adds to Magento's customer grid
 * (view/adminhtml/ui_component/customer_listing.xml) from the stored membership
 * (Model\Segment\SegmentMemberStore), so opening the list never resolves a segment.
 */
class SegmentGridFilterPlugin
{
    public const string FILTER = 'ordo_segment_id';

    /**
     * @param array<string, mixed>|string|null $condition
     */
    public function aroundAddFieldToFilter(
        Collection $subject,
        callable $proceed,
        mixed $field,
        mixed $condition = null
    ): Collection {
        if ($field !== self::FILTER) {
            $proceed($field, $condition);

            return $subject;
        }

        $segmentId = is_array($condition) ? ($condition['eq'] ?? null) : $condition;
        $members = $subject->getConnection()->select()
            ->from($subject->getTable('ordo_segment_member'), ['customer_id'])
            ->where('segment_id = ?', is_numeric($segmentId) ? (int) $segmentId : 0);
        $subject->getSelect()->where(sprintf('main_table.entity_id IN (%s)', $members->assemble()));

        return $subject;
    }
}
