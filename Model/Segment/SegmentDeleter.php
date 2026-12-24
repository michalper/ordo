<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Segment;

use Magento\Framework\Exception\LocalizedException;
use Ordo\Automation\Model\ResourceModel\Segment as SegmentResource;
use Ordo\Automation\Model\Segment;

/**
 * Deletes a segment nothing uses. See docs/adr/0164.
 */
class SegmentDeleter
{
    public function __construct(
        private readonly SegmentResource $segmentResource,
        private readonly SegmentUsage $segmentUsage
    ) {
    }

    /**
     * @throws LocalizedException when a campaign, segment, ad audience or cart price rule uses it
     */
    public function delete(Segment $segment): void
    {
        $usedBy = $this->segmentUsage->describe((int) $segment->getEntityId());
        if ($usedBy !== []) {
            throw new LocalizedException(__(
                '"%1" is still used by: %2. Remove it there first.',
                $segment->getName(),
                implode(', ', $usedBy)
            ));
        }

        // Condition rows cascade-delete via the FK ON DELETE CASCADE in db_schema.xml.
        $this->segmentResource->delete($segment);
    }
}
