<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Segment;

use Magento\Framework\App\Request\DataPersistorInterface;
use Magento\Ui\DataProvider\AbstractDataProvider;
use Ordo\Automation\Model\Condition\GroupRowNormalizer;
use Ordo\Automation\Model\ResourceModel\Segment\CollectionFactory as SegmentCollectionFactory;
use Ordo\Automation\Model\ResourceModel\Segment\Condition\CollectionFactory as SegmentConditionCollectionFactory;
use Ordo\Automation\Model\ResourceModel\Segment\Website\CollectionFactory as SegmentWebsiteCollectionFactory;

/**
 * Feeds the segment edit form, including its condition editor
 * (view/adminhtml/web/js/segment-condition-field.js).
 */
class DataProvider extends AbstractDataProvider
{
    protected ?array $loadedData = null;

    /**
     * @param array<string, mixed> $meta
     * @param array<string, mixed> $data
     */
    public function __construct(
        $name,
        $primaryFieldName,
        $requestFieldName,
        SegmentCollectionFactory $collectionFactory,
        private readonly SegmentConditionCollectionFactory $segmentConditionCollectionFactory,
        private readonly SegmentWebsiteCollectionFactory $segmentWebsiteCollectionFactory,
        private readonly DataPersistorInterface $dataPersistor,
        array $meta = [],
        array $data = []
    ) {
        $this->collection = $collectionFactory->create();
        parent::__construct($name, $primaryFieldName, $requestFieldName, $meta, $data);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getData(): array
    {
        if ($this->loadedData !== null) {
            return $this->loadedData;
        }

        $this->loadedData = [];

        foreach ($this->collection->getItems() as $segment) {
            /** @var array<string, mixed> $segmentData */
            $segmentData = $segment->getData();
            $segmentId = (int) $segment->getEntityId();

            // Nested twice because the form posts it that way: conditions[conditions][...], see
            // segment-condition-field.js and SegmentSaveProcessor.
            $segmentData['conditions'] = ['conditions' => $this->loadConditionRows($segmentId)];
            $segmentData['website_ids'] = $this->loadWebsiteIds($segmentId);

            $this->loadedData[$segmentId] = $segmentData;
        }

        /** @var array<string, mixed>|null $persisted */
        $persisted = $this->dataPersistor->get('ordo_segment');
        if ($persisted) {
            $segmentId = (int) ($persisted['entity_id'] ?? 0);
            if ($segmentId) {
                $this->loadedData[$segmentId] = $persisted;
            }
            $this->dataPersistor->clear('ordo_segment');
        }

        return $this->loadedData;
    }

    /**
     * Spreads the saved params back into the row's dedicated fields (tag, amount, ...) too —
     * not just params_json — so the switcherConfig fields in ordo_segment_form.xml (mirrored
     * from the campaign form's own — see Model\Campaign\DataProvider::loadChildRows(), same
     * reasoning) pre-populate correctly when editing an existing segment, instead of only
     * showing the raw JSON with every dedicated field blank. A 'group' row's params
     * ({"logic": ..., "conditions": [...]}) get mapped into group_logic/group_conditions
     * instead — see ordo_segment_form.xml's own group_logic/group_conditions fields and
     * Model\Condition\GroupRowNormalizer::toParamsJson(), the save-side counterpart.
     *
     * @return int[]
     */
    private function loadWebsiteIds(int $segmentId): array
    {
        $collection = $this->segmentWebsiteCollectionFactory->create();
        $collection->addSegmentFilter($segmentId);

        $websiteIds = [];
        foreach ($collection as $row) {
            $websiteIds[] = $row->getWebsiteId();
        }

        return $websiteIds;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function loadConditionRows(int $segmentId): array
    {
        $collection = $this->segmentConditionCollectionFactory->create();
        $collection->addSegmentFilter($segmentId);

        $rows = [];
        foreach ($collection as $row) {
            $type = (string) $row->getType();

            if ($type === 'group') {
                $rows[] = GroupRowNormalizer::savedParamsToRow((array) $row->getParams());
                continue;
            }

            $rows[] = $this->buildLeafRowData($type, (string) $row->getParamsJson());
        }

        return $rows;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildLeafRowData(string $type, string $paramsJson): array
    {
        $decoded = json_decode($paramsJson, true);

        /** @var array<string, mixed> $rowData */
        $rowData = [
            'type' => $type,
            'params_json' => $paramsJson,
        ];

        if (is_array($decoded)) {
            $rowData += $decoded;
        }

        return $this->restringifyJsonDedicatedFields($rowData);
    }

    /**
     * SegmentSaveProcessor::JSON_DEDICATED_PARAM_FIELDS's own list, array-valued dedicated
     * fields - the spread above (`$rowData += $decoded`) puts a real PHP array under 'tags' for
     * the tag/visitor_tag condition types, while a form row carries them as a JSON-encoded string,
     * the same shape SegmentSaveProcessor accepts.
     *
     * @param array<string, mixed> $rowData
     * @return array<string, mixed>
     */
    private function restringifyJsonDedicatedFields(array $rowData): array
    {
        if (isset($rowData['tags']) && is_array($rowData['tags'])) {
            $rowData['tags'] = json_encode($rowData['tags']) ?: '[]';
        }

        return $rowData;
    }
}
