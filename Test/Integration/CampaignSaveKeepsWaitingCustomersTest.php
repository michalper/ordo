<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\ObjectManagerInterface;
use Ordo\Automation\Model\Campaign\CampaignSaveProcessor;
use Ordo\Automation\Model\Campaign\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A customer waiting for a delayed step is a row pointing at that action, removed with it by the
 * foreign key. Saving the campaign must therefore keep the rows of the actions still in the form.
 * Everything is rolled back.
 *
 * Run from the Magento root: vendor/bin/phpunit --bootstrap app/bootstrap.php
 * vendor/michalper/ordo/Test/Integration/CampaignSaveKeepsWaitingCustomersTest.php
 */
class CampaignSaveKeepsWaitingCustomersTest extends TestCase
{
    private static ObjectManagerInterface $objectManager;

    private AdapterInterface $connection;
    private int $campaignId;

    public static function setUpBeforeClass(): void
    {
        require_once BP . '/app/bootstrap.php';
        self::$objectManager = Bootstrap::create(BP, $_SERVER)->getObjectManager();
        self::$objectManager->get(State::class)->setAreaCode('adminhtml');
    }

    protected function setUp(): void
    {
        $this->connection = self::$objectManager->get(ResourceConnection::class)->getConnection();
        $this->connection->beginTransaction();

        $this->campaignId = (int) self::$objectManager->get(CampaignSaveProcessor::class)->process([
            'name' => 'Ordo waiting customers test ' . uniqid('', true),
            'enabled' => 0,
            'triggers' => ['triggers' => [['trigger_event' => 'customer_registered']]],
            'actions' => ['actions' => [
                ['type' => 'add_tag', 'tags' => '["first"]'],
                ['type' => 'add_tag', 'tags' => '["second"]', 'delay_minutes' => '60'],
                ['type' => 'add_tag', 'tags' => '["third"]', 'delay_minutes' => '60'],
            ]],
        ])->getEntityId();
        foreach ($this->actionIds() as $actionId) {
            $this->connection->insert($this->table('ordo_campaign_scheduled_action'), [
                'campaign_id' => $this->campaignId,
                'resume_action_id' => $actionId,
                'context' => '{}',
                'run_at' => '2099-01-01 00:00:00',
            ]);
        }
    }

    protected function tearDown(): void
    {
        $this->connection->rollBack();
    }

    public function testSavingTheLoadedFormKeepsEveryoneWaiting(): void
    {
        $before = $this->actionIds();
        $form = $this->loadedForm();
        $form['name'] = 'Renamed';

        self::$objectManager->get(CampaignSaveProcessor::class)->process($form);

        self::assertSame($before, $this->actionIds());
        self::assertSame($before, $this->waitingFor());
    }

    public function testMovingAndRemovingStepsDropsOnlyThoseWaitingForTheRemovedStep(): void
    {
        [$first, $second, $third] = $this->actionIds();
        $form = $this->loadedForm();
        $rows = $form['actions']['actions'];
        $form['actions']['actions'] = [
            $rows[2],
            ['type' => 'add_tag', 'tags' => '["new"]'],
            $rows[0],
        ];

        self::$objectManager->get(CampaignSaveProcessor::class)->process($form);

        $after = $this->actionIds();
        self::assertCount(3, $after);
        self::assertSame([$third, $first], [$after[0], $after[2]]);
        self::assertGreaterThan($third, $after[1]);
        self::assertSame([$first, $third], $this->waitingFor());
        self::assertNotContains($second, $after);
    }

    /**
     * @return array<string, mixed>
     */
    private function loadedForm(): array
    {
        return self::$objectManager->create(DataProvider::class, [
            'name' => 'ordo_campaign_form_data_source',
            'primaryFieldName' => 'entity_id',
            'requestFieldName' => 'entity_id',
        ])->getData()[$this->campaignId];
    }

    /**
     * @return int[] in chain order
     */
    private function actionIds(): array
    {
        return array_map(intval(...), $this->connection->fetchCol(
            $this->connection->select()->from($this->table('ordo_campaign_action'), ['entity_id'])
                ->where('campaign_id = ?', $this->campaignId)->order('sort_order')
        ));
    }

    /**
     * @return int[]
     */
    private function waitingFor(): array
    {
        return array_map(intval(...), $this->connection->fetchCol(
            $this->connection->select()->from($this->table('ordo_campaign_scheduled_action'), ['resume_action_id'])
                ->where('campaign_id = ?', $this->campaignId)->order('resume_action_id')
        ));
    }

    private function table(string $name): string
    {
        return self::$objectManager->get(ResourceConnection::class)->getTableName($name);
    }
}
