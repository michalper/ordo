<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\Campaign;

use Magento\Framework\App\Request\DataPersistorInterface;
use Ordo\Automation\Model\Campaign;
use Ordo\Automation\Model\Campaign\DataProvider;
use Ordo\Automation\Model\CampaignAction;
use Ordo\Automation\Model\CampaignCondition;
use Ordo\Automation\Model\CampaignWebsite;
use Ordo\Automation\Model\ResourceModel\Campaign\Action\Collection as ActionCollection;
use Ordo\Automation\Model\ResourceModel\Campaign\Action\CollectionFactory as ActionCollectionFactory;
use Ordo\Automation\Model\ResourceModel\Campaign\Collection as CampaignCollection;
use Ordo\Automation\Model\ResourceModel\Campaign\CollectionFactory as CampaignCollectionFactory;
use Ordo\Automation\Model\ResourceModel\Campaign\Condition\Collection as ConditionCollection;
use Ordo\Automation\Model\ResourceModel\Campaign\Condition\CollectionFactory as ConditionCollectionFactory;
use Ordo\Automation\Model\ResourceModel\Campaign\Trigger\Collection as TriggerCollection;
use Ordo\Automation\Model\ResourceModel\Campaign\Trigger\CollectionFactory as TriggerCollectionFactory;
use Ordo\Automation\Model\ResourceModel\Campaign\Website\Collection as WebsiteCollection;
use Ordo\Automation\Model\ResourceModel\Campaign\Website\CollectionFactory as WebsiteCollectionFactory;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;

class DataProviderTest extends TestCase
{
    private TriggerCollectionFactory $triggerCollectionFactory;
    private ConditionCollectionFactory $conditionCollectionFactory;
    private ActionCollectionFactory $actionCollectionFactory;
    private WebsiteCollectionFactory $websiteCollectionFactory;
    private DataPersistorInterface $dataPersistor;

    protected function setUp(): void
    {
        $this->triggerCollectionFactory = $this->createStub(TriggerCollectionFactory::class);
        $this->triggerCollectionFactory->method('create')->willReturn($this->makeEmptyTriggerCollection());
        $this->conditionCollectionFactory = $this->createStub(ConditionCollectionFactory::class);
        $this->actionCollectionFactory = $this->createStub(ActionCollectionFactory::class);
        $this->websiteCollectionFactory = $this->createStub(WebsiteCollectionFactory::class);
        $this->websiteCollectionFactory->method('create')->willReturn($this->makeEmptyWebsiteCollection());
        $this->dataPersistor = $this->createMock(DataPersistorInterface::class);
    }

    private function makeProvider(CampaignCollection $collection): DataProvider
    {
        $collectionFactory = $this->createStub(CampaignCollectionFactory::class);
        $collectionFactory->method('create')->willReturn($collection);

        return new DataProvider(
            'ordo_campaign_form_data_source',
            'entity_id',
            'entity_id',
            $collectionFactory,
            $this->triggerCollectionFactory,
            $this->conditionCollectionFactory,
            $this->actionCollectionFactory,
            $this->websiteCollectionFactory,
            $this->dataPersistor
        );
    }

    private function makeEmptyTriggerCollection(): TriggerCollection
    {
        $collection = $this->createStub(TriggerCollection::class);
        $collection->method('addCampaignFilter');
        $collection->method('getIterator')->willReturn(new \ArrayIterator([]));

        return $collection;
    }

    private function makeEmptyWebsiteCollection(): WebsiteCollection
    {
        $collection = $this->createStub(WebsiteCollection::class);
        $collection->method('addCampaignFilter');
        $collection->method('getIterator')->willReturn(new \ArrayIterator([]));

        return $collection;
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetDataMergesChildRowsWithDedicatedFields(): void
    {
        $campaign = $this->createStub(Campaign::class);
        $campaign->method('getData')->willReturn(['entity_id' => 1, 'name' => 'Welcome']);
        $campaign->method('getEntityId')->willReturn(1);

        $collection = $this->createStub(CampaignCollection::class);
        $collection->method('getItems')->willReturn([$campaign]);

        $conditionRow = $this->createStub(CampaignCondition::class);
        $conditionRow->method('getType')->willReturn('has_tag');
        $conditionRow->method('getParamsJson')->willReturn(json_encode(['tag' => 'vip']));
        $conditionCollection = $this->createStub(ConditionCollection::class);
        $conditionCollection->method('addCampaignFilter');
        $conditionCollection->method('getIterator')->willReturn(new \ArrayIterator([$conditionRow]));
        $this->conditionCollectionFactory->method('create')->willReturn($conditionCollection);

        $actionRow = $this->createStub(CampaignAction::class);
        $actionRow->method('getType')->willReturn('tag_customer');
        $actionRow->method('getParamsJson')->willReturn(json_encode(['tag' => 'reordered']));
        $actionRow->method('getDelayMinutes')->willReturn(60);
        $actionRow->method('getEntityId')->willReturn(31);
        $actionCollection = $this->createStub(ActionCollection::class);
        $actionCollection->method('addCampaignFilter');
        $actionCollection->method('getIterator')->willReturn(new \ArrayIterator([$actionRow]));
        $this->actionCollectionFactory->method('create')->willReturn($actionCollection);

        $this->dataPersistor->method('get')->willReturn(null);

        $provider = $this->makeProvider($collection);
        $data = $provider->getData();

        // Double-nested: each dynamicRows component's own name AND its own <dataScope> are
        // both the same string (see ordo_campaign_form.xml), and dynamic-rows.js reads/writes
        // each row at that combined path — a flat array here left the component's own elems
        // empty on an existing campaign's edit reload (confirmed via a real CI run).
        self::assertSame('vip', $data[1]['conditions']['conditions'][0]['tag']);
        self::assertSame('reordered', $data[1]['actions']['actions'][0]['tag']);
        self::assertSame(60, $data[1]['actions']['actions'][0]['delay_minutes']);
        self::assertSame(31, $data[1]['actions']['actions'][0]['action_id']);

        // Second call must hit the cached $loadedData branch, not reload from the collection.
        self::assertSame($data, $provider->getData());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetDataPopulatesWebsiteIdsFromTheCampaignWebsiteCollection(): void
    {
        $campaign = $this->createStub(Campaign::class);
        $campaign->method('getData')->willReturn(['entity_id' => 1, 'name' => 'Welcome']);
        $campaign->method('getEntityId')->willReturn(1);

        $collection = $this->createStub(CampaignCollection::class);
        $collection->method('getItems')->willReturn([$campaign]);

        $this->conditionCollectionFactory->method('create')->willReturn($this->makeEmptyConditionCollection());
        $this->actionCollectionFactory->method('create')->willReturn($this->makeEmptyActionCollection());

        $websiteRow = $this->createStub(CampaignWebsite::class);
        $websiteRow->method('getWebsiteId')->willReturn(2);
        $websiteCollection = $this->createStub(WebsiteCollection::class);
        $websiteCollection->method('addCampaignFilter');
        $websiteCollection->method('getIterator')->willReturn(new \ArrayIterator([$websiteRow]));
        // A fresh stub, not setUp()'s shared $this->websiteCollectionFactory - PHPUnit's mock
        // matcher uses the FIRST method('create') stub registered for every call, so a second
        // ->method('create') on the same already-stubbed object would never override setUp()'s
        // own empty-collection default (confirmed directly).
        $this->websiteCollectionFactory = $this->createStub(WebsiteCollectionFactory::class);
        $this->websiteCollectionFactory->method('create')->willReturn($websiteCollection);

        $this->dataPersistor->method('get')->willReturn(null);

        $provider = $this->makeProvider($collection);
        $data = $provider->getData();

        self::assertSame([2], $data[1]['website_ids']);
    }

    /**
     * Regression test: the generic merge above (`$rowData += $decoded`) puts a real PHP array
     * under 'tags'/'variants' for a saved tag/visitor_tag/add_tag or split row - the dynamicRows
     * fields they feed (ordo_campaign_form.xml's own plain text-valued Knockout observables) need
     * a JSON-encoded string, the same shape the client posts back. Only reachable through the
     * collapsible "Campaign Information" section underneath the Flow canvas (which has its own
     * separate read path - see Flow::getFlowDataJson()), but still a real round-trip gap.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testGetDataRestringifiesTagsAndVariantsArraysBackIntoJson(): void
    {
        $campaign = $this->createStub(Campaign::class);
        $campaign->method('getData')->willReturn(['entity_id' => 3, 'name' => 'Welcome']);
        $campaign->method('getEntityId')->willReturn(3);

        $collection = $this->createStub(CampaignCollection::class);
        $collection->method('getItems')->willReturn([$campaign]);

        $conditionRow = $this->createStub(CampaignCondition::class);
        $conditionRow->method('getType')->willReturn('tag');
        $conditionRow->method('getParamsJson')->willReturn(json_encode(['tags' => ['vip'], 'match_mode' => 'any']));
        $conditionCollection = $this->createStub(ConditionCollection::class);
        $conditionCollection->method('addCampaignFilter');
        $conditionCollection->method('getIterator')->willReturn(new \ArrayIterator([$conditionRow]));
        $this->conditionCollectionFactory->method('create')->willReturn($conditionCollection);

        $actionRow = $this->createStub(CampaignAction::class);
        $actionRow->method('getType')->willReturn('split');
        $actionRow->method('getParamsJson')->willReturn(json_encode(['variants' => [['weight' => 1]]]));
        $actionRow->method('getDelayMinutes')->willReturn(0);
        $actionCollection = $this->createStub(ActionCollection::class);
        $actionCollection->method('addCampaignFilter');
        $actionCollection->method('getIterator')->willReturn(new \ArrayIterator([$actionRow]));
        $this->actionCollectionFactory->method('create')->willReturn($actionCollection);

        $this->dataPersistor->method('get')->willReturn(null);

        $data = $this->makeProvider($collection)->getData();

        $conditionRowData = $data[3]['conditions']['conditions'][0];
        $actionRowData = $data[3]['actions']['actions'][0];

        self::assertSame(['vip'], json_decode($conditionRowData['tags'], true));
        self::assertIsString($conditionRowData['tags']);
        self::assertSame([['weight' => 1]], json_decode($actionRowData['variants'], true));
        self::assertIsString($actionRowData['variants']);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetDataKeepsParamsJsonOnlyWhenDecodeFails(): void
    {
        $campaign = $this->createStub(Campaign::class);
        $campaign->method('getData')->willReturn(['entity_id' => 2]);
        $campaign->method('getEntityId')->willReturn(2);

        $collection = $this->createStub(CampaignCollection::class);
        $collection->method('getItems')->willReturn([$campaign]);

        $conditionRow = $this->createStub(CampaignCondition::class);
        $conditionRow->method('getType')->willReturn('has_tag');
        $conditionRow->method('getParamsJson')->willReturn('not-json');
        $conditionCollection = $this->createStub(ConditionCollection::class);
        $conditionCollection->method('addCampaignFilter');
        $conditionCollection->method('getIterator')->willReturn(new \ArrayIterator([$conditionRow]));
        $this->conditionCollectionFactory->method('create')->willReturn($conditionCollection);

        $this->actionCollectionFactory->method('create')->willReturn($this->makeEmptyActionCollection());
        $this->dataPersistor->method('get')->willReturn(null);

        $provider = $this->makeProvider($collection);
        $data = $provider->getData();

        self::assertSame('not-json', $data[2]['conditions']['conditions'][0]['params_json']);
        self::assertArrayNotHasKey('tag', $data[2]['conditions']['conditions'][0]);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetDataIncludesTriggerRows(): void
    {
        $campaign = $this->createStub(Campaign::class);
        $campaign->method('getData')->willReturn(['entity_id' => 1, 'name' => 'Welcome']);
        $campaign->method('getEntityId')->willReturn(1);

        $collection = $this->createStub(CampaignCollection::class);
        $collection->method('getItems')->willReturn([$campaign]);

        $triggerRow = $this->createStub(\Ordo\Automation\Model\CampaignTrigger::class);
        $triggerRow->method('getTriggerEvent')->willReturn('customer_inactive');
        $triggerRow->method('getParamsJson')->willReturn('{"days":"30"}');
        $triggerCollection = $this->createStub(TriggerCollection::class);
        $triggerCollection->method('addCampaignFilter');
        $triggerCollection->method('getIterator')->willReturn(new \ArrayIterator([$triggerRow]));
        $this->triggerCollectionFactory = $this->createStub(TriggerCollectionFactory::class);
        $this->triggerCollectionFactory->method('create')->willReturn($triggerCollection);

        $this->conditionCollectionFactory->method('create')->willReturn($this->makeEmptyConditionCollection());
        $this->actionCollectionFactory->method('create')->willReturn($this->makeEmptyActionCollection());
        $this->dataPersistor->method('get')->willReturn(null);

        $provider = $this->makeProvider($collection);
        $data = $provider->getData();

        // params_json too: the plain "Save Campaign" posts these rows back as they are, and
        // without it the trigger's own settings were saved as {}.
        self::assertSame(
            ['trigger_event' => 'customer_inactive', 'params_json' => '{"days":"30"}'],
            $data[1]['triggers']['triggers'][0]
        );
    }

    public function testGetDataAppliesPersistedDataAndClearsIt(): void
    {
        $collection = $this->createStub(CampaignCollection::class);
        $collection->method('getItems')->willReturn([]);

        $this->conditionCollectionFactory->method('create')->willReturn(
            $this->makeEmptyConditionCollection()
        );
        $this->actionCollectionFactory->method('create')->willReturn(
            $this->makeEmptyActionCollection()
        );

        $this->dataPersistor->method('get')->willReturnMap([['ordo_campaign', ['entity_id' => 5, 'name' => 'Draft']]]);
        $this->dataPersistor->expects(self::once())->method('clear')->with('ordo_campaign');

        $provider = $this->makeProvider($collection);
        $data = $provider->getData();

        self::assertSame(['entity_id' => 5, 'name' => 'Draft'], $data[5]);
    }

    private function makeEmptyConditionCollection(): ConditionCollection
    {
        $collection = $this->createStub(ConditionCollection::class);
        $collection->method('addCampaignFilter');
        $collection->method('getIterator')->willReturn(new \ArrayIterator([]));

        return $collection;
    }

    private function makeEmptyActionCollection(): ActionCollection
    {
        $collection = $this->createStub(ActionCollection::class);
        $collection->method('addCampaignFilter');
        $collection->method('getIterator')->willReturn(new \ArrayIterator([]));

        return $collection;
    }
}
