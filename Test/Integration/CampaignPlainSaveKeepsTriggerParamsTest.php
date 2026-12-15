<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Framework\App\Bootstrap;
use Magento\Framework\ObjectManagerInterface;
use Ordo\Automation\Model\Campaign\CampaignSaveProcessor;
use Ordo\Automation\Model\Campaign\DataProvider;
use Ordo\Automation\Model\ResourceModel\Campaign as CampaignResource;
use Ordo\Automation\Model\ResourceModel\Campaign\Trigger\CollectionFactory as TriggerCollectionFactory;
use PHPUnit\Framework\TestCase;

/**
 * The plain "Save Campaign" button posts the edit form's data back as it was loaded. The
 * triggers part of that data used to carry only the trigger event, so an untouched save wiped
 * the trigger's own settings (customer_inactive's days, a schedule's cron expression) to {}.
 *
 * Run from the Magento root: vendor/bin/phpunit --bootstrap app/bootstrap.php
 * vendor/michalper/ordo/Test/Integration/CampaignPlainSaveKeepsTriggerParamsTest.php
 */
class CampaignPlainSaveKeepsTriggerParamsTest extends TestCase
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

    public function testSavingTheLoadedFormDataUnchangedKeepsTheTriggerSettings(): void
    {
        $processor = self::$objectManager->get(CampaignSaveProcessor::class);
        $this->campaignId = (int) $processor->process([
            'name' => 'Ordo plain save trigger params ' . uniqid('', true),
            'enabled' => 0,
            'triggers' => ['triggers' => [['trigger_event' => 'customer_inactive', 'days' => '30']]],
            'actions' => ['actions' => [['type' => 'add_tag', 'tags' => '["qa"]']]],
        ])->getEntityId();

        $provider = self::$objectManager->create(DataProvider::class, [
            'name' => 'ordo_campaign_form_data_source',
            'primaryFieldName' => 'entity_id',
            'requestFieldName' => 'entity_id',
        ]);
        $formData = $provider->getData()[$this->campaignId];

        $processor->process($formData);

        $triggers = self::$objectManager->get(TriggerCollectionFactory::class)->create();
        $triggers->addCampaignFilter($this->campaignId);
        $trigger = $triggers->getFirstItem();
        self::assertSame('customer_inactive', $trigger->getTriggerEvent());
        self::assertSame(['days' => '30'], json_decode((string) $trigger->getParamsJson(), true));
    }
}
