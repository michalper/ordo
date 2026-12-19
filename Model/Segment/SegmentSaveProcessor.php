<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Segment;

use Magento\Framework\App\ResourceConnection;
use Ordo\Automation\Model\Campaign\ConditionPool;
use Ordo\Automation\Model\Campaign\ParamFieldsNormalizer;
use Ordo\Automation\Model\Condition\GroupRowNormalizer;
use Ordo\Automation\Model\ResourceModel\Segment as SegmentResource;
use Ordo\Automation\Model\ResourceModel\Segment\Condition as SegmentConditionResource;
use Ordo\Automation\Model\ResourceModel\Segment\Condition\CollectionFactory as SegmentConditionCollectionFactory;
use Ordo\Automation\Model\ResourceModel\Segment\Website as SegmentWebsiteResource;
use Ordo\Automation\Model\ResourceModel\Segment\Website\CollectionFactory as SegmentWebsiteCollectionFactory;
use Ordo\Automation\Model\Segment;
use Ordo\Automation\Model\SegmentConditionFactory;
use Ordo\Automation\Model\SegmentFactory;
use Ordo\Automation\Model\SegmentWebsite;
use Ordo\Automation\Model\SegmentWebsiteFactory;
use Ordo\Automation\Model\Shared\WebsiteScopeSaver;

/**
 * Persists the segment row plus its condition child rows in one request — same
 * delete-and-reinsert approach as Model\Campaign\CampaignSaveProcessor for the same reason (a
 * segment realistically has a handful of conditions, not hundreds).
 *
 * Extracted from Controller\Adminhtml\Segment\Save so the persistence logic can be unit tested
 * and reused without a controller in the loop; the controller still owns the
 * HTTP/session/redirect concerns.
 */
class SegmentSaveProcessor
{
    /**
     * Applies to both the top-level conditions list and a single group's own nested list - the
     * admin UI has no client-side equivalent cap (Magento_Ui's dynamic-rows.js in this version
     * has no built-in "max records" option to hook into), so this is the actual enforcement
     * point: extra rows beyond the 10th are silently dropped rather than saved, matching
     * ordo_segment_form.xml's own "up to 10" notice text.
     */
    private const int MAX_CONDITIONS_PER_LIST = GroupRowNormalizer::MAX_CONDITIONS_PER_LIST;

    public function __construct(
        private readonly ConditionPool $conditionPool,
        private readonly SegmentFactory $segmentFactory,
        private readonly SegmentResource $segmentResource,
        private readonly SegmentConditionFactory $segmentConditionFactory,
        private readonly SegmentConditionResource $segmentConditionResource,
        private readonly SegmentConditionCollectionFactory $segmentConditionCollectionFactory,
        private readonly SegmentWebsiteFactory $segmentWebsiteFactory,
        private readonly SegmentWebsiteResource $segmentWebsiteResource,
        private readonly SegmentWebsiteCollectionFactory $segmentWebsiteCollectionFactory,
        private readonly WebsiteScopeSaver $websiteScopeSaver,
        private readonly ResourceConnection $resourceConnection
    ) {
    }

    /**
     * Loads the segment (when an entity_id was posted), applies the posted fields, saves it,
     * and rebuilds its condition child rows. Returns the saved segment so the caller can read
     * back the entity_id for redirects/messages.
     *
     * @param array<string, mixed> $data
     */
    public function process(array $data): Segment
    {
        $entityId = (int) ($data['entity_id'] ?? 0);
        $segment = $this->segmentFactory->create();

        if ($entityId) {
            $this->segmentResource->load($segment, $entityId);
        }

        $segment->setName((string) ($data['name'] ?? ''));
        $segment->setEnabled(!empty($data['enabled']));
        $segment->setCustomerFacing(!empty($data['customer_facing']));
        $segment->setConditionLogic((string) ($data['condition_logic'] ?? 'all'));
        // The stored audience size was counted for the previous definition: clearing its timestamp
        // lets the next Refresh/mass action/cron pass recount it right away instead of treating it
        // as fresh (AudienceSizeRecountState::COOLDOWN_SECONDS).
        $segment->setData('audience_size_computed_at', null);
        // Same for the stored membership (Model\Segment\SegmentMemberStore): its rows belong to the
        // old definition, so readers treat the segment as not computed until the next recount.
        $segment->setData('members_computed_at', null);

        /** @var array<int, array<string, mixed>> $conditionRows */
        $conditionRows = (array) ($data['conditions']['conditions'] ?? []);
        $websiteIds = (array) ($data['website_ids'] ?? []);

        // Wrapped in one transaction for the same reason as Model\Campaign\CampaignSaveProcessor
        // ::process() - every child table here is delete-then-reinsert, only safe if the whole
        // sequence commits or rolls back together.
        $connection = $this->resourceConnection->getConnection();
        $connection->beginTransaction();
        try {
            $this->segmentResource->save($segment);
            $this->saveConditions((int) $segment->getEntityId(), $conditionRows);
            $this->saveWebsites((int) $segment->getEntityId(), $websiteIds);
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }

        return $segment;
    }

    /**
     * @param array<int, string|int> $websiteIds
     */
    private function saveWebsites(int $segmentId, array $websiteIds): void
    {
        $existingWebsites = $this->segmentWebsiteCollectionFactory->create();
        $existingWebsites->addSegmentFilter($segmentId);

        $this->websiteScopeSaver->save(
            $existingWebsites,
            $this->segmentWebsiteResource,
            fn (): SegmentWebsite => $this->segmentWebsiteFactory->create(),
            'segment_id',
            $segmentId,
            $websiteIds
        );
    }

    /**
     * @param array<int, array<string, mixed>> $conditionRows
     */
    private function saveConditions(int $segmentId, array $conditionRows): void
    {
        $existing = $this->segmentConditionCollectionFactory->create();
        $existing->addSegmentFilter($segmentId);
        foreach ($existing as $row) {
            $this->segmentConditionResource->delete($row);
        }

        $sortOrder = 0;
        foreach (array_slice($conditionRows, 0, self::MAX_CONDITIONS_PER_LIST) as $row) {
            if (empty($row['type'])) {
                continue;
            }

            $type = (string) $row['type'];
            $condition = $this->segmentConditionFactory->create();
            $condition->setData([
                'segment_id' => $segmentId,
                'type' => $type,
                'params' => $type === 'group'
                    ? GroupRowNormalizer::toParamsJson($row)
                    : ParamFieldsNormalizer::normalizeRowParams(
                        $row,
                        $this->conditionPool->get($type)?->getParamFields() ?? []
                    ),
                'sort_order' => $sortOrder++,
            ]);
            $this->segmentConditionResource->save($condition);
        }
    }
}
