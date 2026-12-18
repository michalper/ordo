<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Framework\App\Bootstrap;
use Magento\Framework\ObjectManagerInterface;
use Ordo\Automation\Model\Campaign\CampaignSaveProcessor;
use Ordo\Automation\Model\Campaign\DataProvider;
use Ordo\Automation\Model\ResourceModel\Campaign as CampaignResource;
use Ordo\Automation\Model\ResourceModel\Campaign\Condition\CollectionFactory as ConditionCollectionFactory;
use PHPUnit\Framework\TestCase;

/**
 * The plain "Save Campaign" button posts the edit form's data back as it was loaded. A condition
 * group row carries only its saved params_json there, not the group_logic/group_conditions_json
 * fields the Flow canvas posts, so an untouched save used to store the group empty - and an
 * empty group fails closed, so the campaign silently stopped matching anyone.
 *
 * Run from the Magento root: vendor/bin/phpunit --bootstrap app/bootstrap.php
 * vendor/michalper/ordo/Test/Integration/CampaignPlainSaveKeepsConditionGroupsTest.php
 */
class CampaignPlainSaveKeepsConditionGroupsTest extends TestCase
{
    private static ObjectManagerInterface $objectManager;

    private ?int $campaignId = null;

    public static function setUpBeforeClass(): void
    {
        require_once BP . '/app/bootstrap.php';
        self::$objectManager = Bootstrap::create(BP, $_SERVER)->getObjectManager();
        self::$objectManager->get(\Magento\Framework\App\State::class)->setAreaCode('adminhtml');
    }

    protected function tearDown(): void
    {
        if ($this->campaignId !== null) {
            $resource = self::$objectManager->get(CampaignResource::class);
            $resource->getConnection()->delete(
                $resource->getMainTable(),
                ['entity_id = ?' => $this->campaignId]
            );
        }
    }

    public function testSavingTheLoadedFormDataUnchangedKeepsTheConditionGroup(): void
    {
        $processor = self::$objectManager->get(CampaignSaveProcessor::class);
        $this->campaignId = (int) $processor->process([
            'name' => 'Ordo plain save condition group ' . uniqid('', true),
            'enabled' => 0,
            'triggers' => ['triggers' => [['trigger_event' => 'customer_registered']]],
            'conditions' => ['conditions' => [[
                'type' => 'group',
                'group_logic' => 'any',
                'group_conditions_json' => (string) json_encode([
                    ['type' => 'tag', 'params' => ['tag' => 'vip']],
                    [
                        'type' => 'group',
                        'group_logic' => 'all',
                        'group_conditions_json' => (string) json_encode([
                            ['type' => 'tag', 'params' => ['tag' => 'wholesale']],
                        ]),
                    ],
                ]),
            ]]],
            'actions' => ['actions' => [['type' => 'add_tag', 'tags' => '["qa"]']]],
        ])->getEntityId();
        $savedParams = $this->savedGroupParams();

        $provider = self::$objectManager->create(DataProvider::class, [
            'name' => 'ordo_campaign_form_data_source',
            'primaryFieldName' => 'entity_id',
            'requestFieldName' => 'entity_id',
        ]);
        $formData = $provider->getData()[$this->campaignId];

        $processor->process($formData);

        self::assertSame('any', $savedParams['logic']);
        self::assertCount(2, $savedParams['conditions']);
        self::assertSame($savedParams, $this->savedGroupParams());
    }

    /**
     * @return array<string, mixed>
     */
    private function savedGroupParams(): array
    {
        $conditions = self::$objectManager->get(ConditionCollectionFactory::class)->create();
        $conditions->addCampaignFilter((int) $this->campaignId);
        $condition = $conditions->getFirstItem();
        self::assertSame('group', $condition->getType());

        return (array) json_decode((string) $condition->getParamsJson(), true);
    }
}
