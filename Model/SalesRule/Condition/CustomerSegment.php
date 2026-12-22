<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\SalesRule\Condition;

use Magento\Framework\Model\AbstractModel;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address;
use Magento\Quote\Model\Quote\Item\AbstractItem;
use Magento\Rule\Model\Condition\AbstractCondition;
use Magento\Rule\Model\Condition\Context;
use Ordo\Automation\Model\Config\Source\SegmentOptions;
use Ordo\Automation\Model\Segment\SegmentMatcher;

/**
 * "Customer is / is not in Ordo segment X" as a cart price rule condition, so a discount can be
 * limited to a segment (VIPs, lapsed customers, a lead-score band...) without a campaign
 * generating coupons for it. Added to the rule's condition picker by
 * Observer\AddSegmentSalesRuleCondition.
 *
 * Membership is evaluated live with the same SegmentMatcher the in_segment campaign condition
 * uses, so the rule always agrees with what the segment's own page shows. A guest is never in a
 * segment (segments are sets of customer accounts), so "is in" never matches a guest and
 * "is not in" does. A disabled segment matches nobody either way (see validate()).
 */
class CustomerSegment extends AbstractCondition
{
    public const string ATTRIBUTE = 'ordo_segment';

    /**
     * Totals are collected several times per request, and every collection validates every rule:
     * one segment evaluation per segment and customer is enough.
     *
     * @var array<string, bool>
     */
    private array $membership = [];

    /** @var array<int, bool> */
    private array $enabledSegments = [];

    /**
     * @param array<string, mixed> $data
     */
    public function __construct(
        Context $context,
        private readonly SegmentMatcher $segmentMatcher,
        private readonly SegmentOptions $segmentOptions,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /**
     * @return $this
     */
    public function loadAttributeOptions()
    {
        $this->setData('attribute_option', [self::ATTRIBUTE => __('Customer is in Ordo segment')]);

        return $this;
    }

    /**
     * Only "is" and "is not": the generic select operators also offer "is undefined", which
     * means nothing for segment membership.
     *
     * @return array<int, array{value: string, label: \Magento\Framework\Phrase}>
     */
    public function getOperatorSelectOptions()
    {
        return [
            ['value' => '==', 'label' => __('is')],
            ['value' => '!=', 'label' => __('is not')],
        ];
    }

    /**
     * @return string
     */
    public function getInputType()
    {
        return 'select';
    }

    /**
     * @return string
     */
    public function getValueElementType()
    {
        return 'select';
    }

    /**
     * @return array<int, array{value: int, label: string}>
     */
    public function getValueSelectOptions()
    {
        return $this->segmentOptions->toOptionArray();
    }

    /**
     * @return bool
     */
    public function validate(AbstractModel $model)
    {
        $quote = $this->quoteOf($model);
        $customerId = $quote instanceof Quote && is_numeric($quote->getCustomerId())
            ? (int) $quote->getCustomerId()
            : 0;
        $segmentId = $this->getValue();
        $isMember = $customerId > 0 && is_numeric($segmentId) && $this->isMember((int) $segmentId, $customerId);
        if ($this->getOperator() !== '!=') {
            return $isMember;
        }

        // A switched-off segment has no members, but "is not in" it must not give the discount
        // to everyone - it fails closed, same as the not_in_segment campaign condition.
        return !$isMember && is_numeric($segmentId) && $this->isEnabled((int) $segmentId);
    }

    /**
     * Rules are validated against the cart's address (and, for item actions, its items); both
     * keep their cart in a property behind getQuote(), not in their data.
     */
    private function quoteOf(AbstractModel $model): ?Quote
    {
        if ($model instanceof Quote) {
            return $model;
        }
        if ($model instanceof Address || $model instanceof AbstractItem) {
            return $model->getQuote();
        }

        return null;
    }

    private function isEnabled(int $segmentId): bool
    {
        return $this->enabledSegments[$segmentId] ??= $this->segmentMatcher->isSegmentEnabled($segmentId);
    }

    private function isMember(int $segmentId, int $customerId): bool
    {
        $key = $segmentId . ':' . $customerId;

        return $this->membership[$key] ??= $this->segmentMatcher->isCustomerInSegment($segmentId, $customerId);
    }
}
