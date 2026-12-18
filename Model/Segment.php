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
     * 'all' (AND, the historical/default behavior) or 'any' (OR) across this segment's
     * conditions — see SegmentMatcher/SegmentMemberResolver, the two places that actually read
     * this to decide how to combine per-condition results.
     */
}
