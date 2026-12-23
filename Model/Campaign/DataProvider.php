<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Campaign;

use Magento\Framework\App\Request\DataPersistorInterface;
use Magento\Ui\DataProvider\AbstractDataProvider;
use Ordo\Automation\Model\ResourceModel\Campaign\Action\CollectionFactory as CampaignActionCollectionFactory;
use Ordo\Automation\Model\ResourceModel\Campaign\CollectionFactory as CampaignCollectionFactory;
use Ordo\Automation\Model\ResourceModel\Campaign\Condition\Collection as CampaignConditionCollection;
use Ordo\Automation\Model\ResourceModel\Campaign\Condition\CollectionFactory as CampaignConditionCollectionFactory;
use Ordo\Automation\Model\ResourceModel\Campaign\Trigger\CollectionFactory as CampaignTriggerCollectionFactory;
use Ordo\Automation\Model\ResourceModel\Campaign\Website\CollectionFactory as CampaignWebsiteCollectionFactory;

/**
 * Feeds the campaign edit form, including the three dynamicRows sections (triggers,
 * conditions, actions) — those aren't columns on ordo_campaign itself, so they're loaded
 * separately here and nested into each campaign's data array under the same keys the form's
 * dynamicRows fields expect (see ordo_campaign_form.xml).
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
        CampaignCollectionFactory $collectionFactory,
        private readonly CampaignTriggerCollectionFactory $campaignTriggerCollectionFactory,
        private readonly CampaignConditionCollectionFactory $campaignConditionCollectionFactory,
        private readonly CampaignActionCollectionFactory $campaignActionCollectionFactory,
        private readonly CampaignWebsiteCollectionFactory $campaignWebsiteCollectionFactory,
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

        foreach ($this->collection->getItems() as $campaign) {
            /** @var array<string, mixed> $campaignData */
            $campaignData = $campaign->getData();
            $campaignId = (int) $campaign->getEntityId();

            // Each dynamicRows component's own name AND its own <dataScope> are both the same
            // string (triggers/conditions/actions — see ordo_campaign_form.xml) —
            // Magento_Ui/js/dynamic-rows/dynamic-rows.js reads/writes each row at
            // `${dataScope}.${index}.${rowIndex}...`, so the loaded data needs that same double
            // nesting, not a flat array, or the component's own elems stay empty on an existing
            // campaign's edit reload (confirmed via a real CI run against the sibling Segment
            // form's identical bug: the dynamicRows component itself reported visible=true,
            // elems.length=0).
            $campaignData['triggers'] = ['triggers' => $this->loadTriggerRows($campaignId)];
            $campaignData['conditions'] = ['conditions' => $this->loadChildRows(
                $this->campaignConditionCollectionFactory->create(),
                $campaignId
            )];
            $campaignData['actions'] = ['actions' => $this->loadActionRows($campaignId)];
            // Flat, not double-nested like the dynamicRows sections above - website_ids is a
            // plain multiselect field (dataScope: website_ids), same shape Magento core's own
            // Cart Price Rule form uses for the same field name.
            $campaignData['website_ids'] = $this->loadWebsiteIds($campaignId);

            $this->loadedData[$campaignId] = $campaignData;
        }

        /** @var array<string, mixed>|null $persisted */
        $persisted = $this->dataPersistor->get('ordo_campaign');
        if ($persisted) {
            $campaignId = (int) ($persisted['entity_id'] ?? 0);
            if ($campaignId) {
                $this->loadedData[$campaignId] = $persisted;
            }
            $this->dataPersistor->clear('ordo_campaign');
        }

        return $this->loadedData;
    }

    /**
     * Spreads the saved params back into the row's dedicated fields (tag, amount, ...) too —
     * not just params_json — so the switcherConfig fields in ordo_campaign_form.xml
     * pre-populate correctly when editing an existing campaign, instead of only showing the
     * raw JSON.
     *
     * @return array<int, array<string, mixed>>
     */
    private function loadChildRows(CampaignConditionCollection $collection, int $campaignId): array
    {
        $collection->addCampaignFilter($campaignId);

        $rows = [];
        foreach ($collection as $row) {
            $paramsJson = $row->getParamsJson();
            $decoded = json_decode($paramsJson, true);

            /** @var array<string, mixed> $rowData */
            $rowData = [
                'type' => $row->getType(),
                'params_json' => $paramsJson,
            ];

            if (is_array($decoded)) {
                $rowData += $decoded;
            }

            $rows[] = $this->restringifyJsonDedicatedFields($rowData);
        }

        return $rows;
    }

    /**
     * Same shape as loadChildRows(), plus delay_minutes — the one field CampaignActionInterface
     * has that CampaignConditionInterface doesn't — and action_id, which tells
     * CampaignSaveProcessor::saveActions() which saved action the row is.
     *
     * @return array<int, array<string, mixed>>
     */
    private function loadActionRows(int $campaignId): array
    {
        $collection = $this->campaignActionCollectionFactory->create();
        $collection->addCampaignFilter($campaignId);

        $rows = [];
        foreach ($collection as $row) {
            $paramsJson = $row->getParamsJson();
            $decoded = json_decode($paramsJson, true);

            /** @var array<string, mixed> $rowData */
            $rowData = [
                'action_id' => (int) $row->getEntityId(),
                'type' => $row->getType(),
                'params_json' => $paramsJson,
                'delay_minutes' => $row->getDelayMinutes(),
            ];

            if (is_array($decoded)) {
                $rowData += $decoded;
            }

            $rows[] = $this->restringifyJsonDedicatedFields($rowData);
        }

        return $rows;
    }

    /**
     * CampaignSaveProcessor::JSON_DEDICATED_PARAM_FIELDS's own list, array-valued dedicated
     * fields - the spread above (`$rowData += $decoded`) puts a real PHP array under these keys,
     * but the dynamicRows fields that feed (ordo_campaign_form.xml's own plain text-valued
     * Knockout observables) need a JSON-encoded string, the same shape the client posts back -
     * without this, re-opening a saved split action's variants, or a tag/visitor_tag/add_tag
     * row's tags, would show empty in this form's own raw dynamicRows view (the Flow canvas has
     * its own separate read path - see Flow::getFlowDataJson() - so this specifically only
     * affects the collapsible "Campaign Information" section underneath it).
     *
     * @param array<string, mixed> $rowData
     * @return array<string, mixed>
     */
    private function restringifyJsonDedicatedFields(array $rowData): array
    {
        foreach (['tags', 'variants'] as $field) {
            if (isset($rowData[$field]) && is_array($rowData[$field])) {
                $rowData[$field] = json_encode($rowData[$field]) ?: '[]';
            }
        }

        return $rowData;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function loadTriggerRows(int $campaignId): array
    {
        $collection = $this->campaignTriggerCollectionFactory->create();
        $collection->addCampaignFilter($campaignId);

        $rows = [];
        /** @var \Ordo\Automation\Model\CampaignTrigger $row */
        foreach ($collection as $row) {
            // params_json too, not just the event: the plain "Save Campaign" button posts these
            // rows straight back, and without it a trigger's own settings (customer_inactive's
            // days, recurring_schedule's cron expression, ...) were saved as {}.
            $rows[] = [
                'trigger_event' => $row->getTriggerEvent(),
                'params_json' => $row->getParamsJson(),
            ];
        }

        return $rows;
    }

    /**
     * @return int[]
     */
    private function loadWebsiteIds(int $campaignId): array
    {
        $collection = $this->campaignWebsiteCollectionFactory->create();
        $collection->addCampaignFilter($campaignId);

        $websiteIds = [];
        foreach ($collection as $row) {
            $websiteIds[] = $row->getWebsiteId();
        }

        return $websiteIds;
    }
}
