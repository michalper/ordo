<?php
declare(strict_types=1);

namespace Ordo\Automation\Model;

use Ordo\Automation\Api\Data\SegmentInterface;
use Ordo\Automation\Model\ResourceModel\Segment as SegmentResource;

/**
 * A saved, reusable set of AND-ed conditions — see etc/db_schema.xml's ordo_segment comment.
 * Built and edited in the admin only. The REST API reads it through Api\SegmentRepositoryInterface
 * but can't change it - see docs/adr/0108.
 */
class Segment extends AbstractNamedToggleableEntityModel implements SegmentInterface
{
    /** Filled only by ResourceModel\Segment::load(), not when segments are read as a collection. */
    public const string LOADED_WEBSITE_IDS = 'loaded_website_ids';

    protected function _construct(): void
    {
        $this->_init(SegmentResource::class);
    }

    public function setName(string $name): self
    {
        $this->setData('name', $name);
        return $this;
    }

    public function setEnabled(bool $enabled): self
    {
        $this->setData('enabled', $enabled);
        return $this;
    }

    public function isEnabled(): bool
    {
        return (bool) $this->getData('enabled');
    }

    public function isCustomerFacing(): bool
    {
        return (bool) $this->getData('customer_facing');
    }

    public function setCustomerFacing(bool $customerFacing): self
    {
        $this->setData('customer_facing', $customerFacing);
        return $this;
    }

    /**
     * The websites this segment is limited to; empty means every website. Only for a segment read
     * with ResourceModel\Segment::load().
     *
     * @return int[]
     */
    public function getLoadedWebsiteIds(): array
    {
        $websiteIds = $this->getData(self::LOADED_WEBSITE_IDS);

        return is_string($websiteIds) ? array_map('intval', explode(',', $websiteIds)) : [];
    }

    /**
     * 'all' (AND, the historical/default behavior) or 'any' (OR) across this segment's
     * conditions — see SegmentMatcher/SegmentMemberResolver, the two places that actually read
     * this to decide how to combine per-condition results.
     */
}
