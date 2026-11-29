<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\GraphQl\Resolver;

use Magento\Framework\GraphQl\Config\Element\Field;
use Magento\Framework\GraphQl\Query\Resolver\ContextInterface as BaseContextInterface;
use Magento\Framework\GraphQl\Query\ResolverInterface;
use Magento\Framework\GraphQl\Schema\Type\ResolveInfo;
use Ordo\Automation\Model\GraphQl\CustomerIdResolver;
use Ordo\Automation\Model\ResourceModel\Segment\CollectionFactory as SegmentCollectionFactory;
use Ordo\Automation\Model\Segment;
use Ordo\Automation\Model\Segment\SegmentMatcher;

/**
 * The logged-in customer's own customer_facing segment memberships, for storefront
 * personalization - same "loop over enabled segments, call SegmentMatcher::isCustomerInSegment()
 * per segment" shape Model\Customer360\Customer360SnapshotBuilder::getMatchingSegmentNames()
 * already uses for a single-customer view (the right tradeoff here too: this is inherently a
 * one-customer-per-request query, so there's nothing to batch/amortize the way
 * Block\Adminhtml\Rfm\Grid\Column\MatchingSegments does for a whole grid page). Filtered further
 * to customer_facing = 1 - most segments are internal/operational (named/built for an admin's own
 * purposes, e.g. a Segment Blast trigger or an "In Segment" condition elsewhere), not something
 * safe to expose by name to a storefront - see docs/adr/0096-graphql-my-segments.md. Identity
 * comes from CustomerIdResolver, not Magento\Customer\Model\Session - same reasoning as
 * Resolver\Offers.
 */
class MySegments implements ResolverInterface
{
    public function __construct(
        private readonly CustomerIdResolver $customerIdResolver,
        private readonly SegmentCollectionFactory $segmentCollectionFactory,
        private readonly SegmentMatcher $segmentMatcher
    ) {
    }

    /**
     * @param array<string, mixed>|null $value
     * @param array<string, mixed>|null $args
     * @return array<int, array{entity_id: int, name: string}>
     * @inheritDoc
     */
    public function resolve(
        Field $field,
        $context,
        ResolveInfo $info,
        ?array $value = null,
        ?array $args = null
    ) {
        /** @var BaseContextInterface $context */
        $customerId = $this->customerIdResolver->resolveCustomerId($context);
        if ($customerId === null) {
            return [];
        }

        $segments = $this->segmentCollectionFactory->create();
        $segments->addFieldToFilter('enabled', '1');
        $segments->addFieldToFilter('customer_facing', '1');

        $matches = [];
        foreach ($segments as $segment) {
            // The Collection's own iterator has no generic item-type annotation for PHPStan to
            // carry through, hence the real (not type-level-only) instanceof guard - a Segment
            // row that somehow isn't one is skipped the same safe-failure direction as a
            // malformed one elsewhere in this module, not a mixed-type override.
            if (!$segment instanceof Segment) {
                continue;
            }

            $segmentId = (int) $segment->getEntityId();
            if ($this->segmentMatcher->isCustomerInSegment($segmentId, $customerId)) {
                $matches[] = ['entity_id' => $segmentId, 'name' => (string) $segment->getName()];
            }
        }

        return $matches;
    }
}
