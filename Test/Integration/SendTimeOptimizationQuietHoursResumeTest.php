<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\CustomerInterfaceFactory;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\ObjectManagerInterface;
use Magento\Framework\Registry;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\Store\Model\StoreManagerInterface;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\Campaign;
use Ordo\Automation\Model\Campaign\CustomerTimezoneResolver;
use Ordo\Automation\Model\Campaign\QuietHoursGate;
use Ordo\Automation\Model\Campaign\SendTimeOptimizationGate;
use Ordo\Automation\Model\Campaign\SendTimeOptimizer;
use Ordo\Automation\Model\CampaignAction;
use Ordo\Automation\Model\CampaignActionFactory;
use Ordo\Automation\Model\CampaignFactory;
use Ordo\Automation\Model\CampaignScheduledAction;
use Ordo\Automation\Model\ResourceModel\Campaign as CampaignResource;
use Ordo\Automation\Model\ResourceModel\Campaign\Action as CampaignActionResource;
use Ordo\Automation\Model\ResourceModel\Campaign\ScheduledAction as CampaignScheduledActionResource;
use Ordo\Automation\Model\ResourceModel\Campaign\ScheduledAction\CollectionFactory as ScheduledActionCollectionFactory;
use PHPUnit\Framework\TestCase;

/**
 * Send-time optimization combined with quiet hours (21-08, customer's best hour 22) used to defer
 * the same email forever: 10:00 -> optimal-hour defer to 22:00 -> quiet-hours defer to 08:00 ->
 * optimal-hour defer back to 22:00 -> ... This walks that cycle through the real
 * CampaignDispatcher::deferActionUntil() and the real ordo_campaign_scheduled_action row, reading
 * each resumed attempt's context back from the database the same way
 * Cron\RunScheduledCampaignActions does (CampaignScheduledAction::getContext()), so it proves the
 * "already waited for the optimal hour" marker survives persistence, not just an in-memory array.
 *
 * Only the clock, the customer's best hour, the timezone (UTC) and the quiet-hours config are
 * stubbed; everything else is real DI. No transactional rollback - tearDown() deletes the campaign
 * (cascading its action/scheduled rows) and the customer.
 */
class SendTimeOptimizationQuietHoursResumeTest extends TestCase
{
    private static ObjectManagerInterface $objectManager;

    private int $campaignId = 0;
    private int $customerId = 0;
    private int $nowTimestamp = 0;

    public static function setUpBeforeClass(): void
    {
        require_once BP . '/app/bootstrap.php';
        $bootstrap = Bootstrap::create(BP, $_SERVER);
        self::$objectManager = $bootstrap->getObjectManager();
        self::$objectManager->get(\Magento\Framework\App\State::class)->setAreaCode('adminhtml');
        self::$objectManager->get(Registry::class)->register('isSecureArea', true);
    }

    protected function tearDown(): void
    {
        if ($this->campaignId > 0) {
            $campaignResource = self::$objectManager->get(CampaignResource::class);
            $campaign = self::$objectManager->get(CampaignFactory::class)->create();
            $campaignResource->load($campaign, $this->campaignId);
            if ($campaign->getEntityId()) {
                $campaignResource->delete($campaign);
            }
        }

        if ($this->customerId > 0) {
            try {
                self::$objectManager->get(CustomerRepositoryInterface::class)->deleteById($this->customerId);
            } catch (\Throwable) {
                // Best-effort cleanup only.
            }
        }
    }

    public function testTheEmailIsReleasedAtQuietHoursEndInsteadOfBeingDeferredForever(): void
    {
        $this->customerId = $this->createCustomer();
        $this->campaignId = $this->createCampaign();
        $actionId = $this->addSendEmailAction($this->campaignId);

        $clock = $this->createStub(DateTime::class);
        $clock->method('gmtTimestamp')->willReturnCallback(fn (): int => $this->nowTimestamp);
        $timezoneResolver = $this->createStub(CustomerTimezoneResolver::class);
        $timezoneResolver->method('resolve')->willReturn(new \DateTimeZone('UTC'));
        $optimizer = $this->createStub(SendTimeOptimizer::class);
        $optimizer->method('getBestHour')->willReturn(22);
        $config = $this->createStub(Config::class);
        $config->method('isQuietHoursEnabled')->willReturn(true);
        $config->method('getQuietHoursStartHour')->willReturn(21);
        $config->method('getQuietHoursEndHour')->willReturn(8);

        $stoGate = self::$objectManager->create(SendTimeOptimizationGate::class, [
            'sendTimeOptimizer' => $optimizer,
            'customerTimezoneResolver' => $timezoneResolver,
            'dateTime' => $clock,
        ]);
        $quietHoursGate = self::$objectManager->create(QuietHoursGate::class, [
            'config' => $config,
            'customerTimezoneResolver' => $timezoneResolver,
            'dateTime' => $clock,
        ]);

        // 10:00 - first attempt, deferred toward the optimal hour.
        $this->nowTimestamp = $this->utc('2026-01-15 10:00:00');
        $context = ['customer_id' => $this->customerId, 'campaign_id' => $this->campaignId];
        self::assertFalse($stoGate->allows($this->customerId, $this->campaignId, $actionId, $context, true, 1));
        $context = $this->takeOnlyScheduledContext('2026-01-15 22:00:00');

        // 22:00 - resumed at the optimal hour, but inside quiet hours.
        $this->nowTimestamp = $this->utc('2026-01-15 22:00:00');
        self::assertTrue($stoGate->allows($this->customerId, $this->campaignId, $actionId, $context, true, 1));
        self::assertFalse($quietHoursGate->allows($this->customerId, $this->campaignId, $actionId, $context, 1));
        $context = $this->takeOnlyScheduledContext('2026-01-16 08:00:00');

        // 08:00 - quiet hours over; this attempt must go out, not be pushed back to 22:00 again.
        $this->nowTimestamp = $this->utc('2026-01-16 08:00:00');
        self::assertTrue(
            $stoGate->allows($this->customerId, $this->campaignId, $actionId, $context, true, 1),
            'the optimal-hour wait already happened once - the resumed attempt must not be deferred toward it again'
        );
        self::assertTrue($quietHoursGate->allows($this->customerId, $this->campaignId, $actionId, $context, 1));
        self::assertSame(0, $this->scheduledCollection()->getSize(), 'nothing may be left scheduled');
    }

    /**
     * Asserts exactly one pending row with the given run_at, deletes it (as the cron does once it
     * picks a row up) and returns its context as read back from the database.
     *
     * @return array<string, mixed>
     */
    private function takeOnlyScheduledContext(string $expectedRunAt): array
    {
        $collection = $this->scheduledCollection();
        self::assertCount(1, $collection);
        /** @var CampaignScheduledAction $row */
        $row = $collection->getFirstItem();
        self::assertSame($expectedRunAt, (string) $row->getRunAt());
        $context = $row->getContext();
        self::$objectManager->get(CampaignScheduledActionResource::class)->delete($row);

        return $context;
    }

    private function scheduledCollection(): \Magento\Framework\Data\Collection\AbstractDb
    {
        $collection = self::$objectManager->get(ScheduledActionCollectionFactory::class)->create();
        $collection->addFieldToFilter('campaign_id', $this->campaignId);

        return $collection;
    }

    private function utc(string $dateTime): int
    {
        return (new \DateTimeImmutable($dateTime, new \DateTimeZone('UTC')))->getTimestamp();
    }

    private function createCampaign(): int
    {
        /** @var Campaign $campaign */
        $campaign = self::$objectManager->get(CampaignFactory::class)->create();
        $campaign->setName('STO + quiet hours integration test ' . uniqid('', true));
        $campaign->setEnabled(true);
        self::$objectManager->get(CampaignResource::class)->save($campaign);

        return (int) $campaign->getEntityId();
    }

    private function addSendEmailAction(int $campaignId): int
    {
        /** @var CampaignAction $action */
        $action = self::$objectManager->get(CampaignActionFactory::class)->create();
        $action->setData([
            'campaign_id' => $campaignId,
            'type' => 'send_email',
            'params' => json_encode(['template' => 'ordo_test', 'use_optimal_send_time' => true]),
            'sort_order' => 0,
            'delay_minutes' => 0,
        ]);
        self::$objectManager->get(CampaignActionResource::class)->save($action);

        return (int) $action->getEntityId();
    }

    private function createCustomer(): int
    {
        $customer = self::$objectManager->get(CustomerInterfaceFactory::class)->create();
        $customer->setEmail('ordo-sto-quiet-hours-test-' . uniqid('', true) . '@example.test');
        $customer->setFirstname('SendTime');
        $customer->setLastname('Test');
        $customer->setWebsiteId((int) self::$objectManager->get(StoreManagerInterface::class)->getWebsite()->getId());

        return (int) self::$objectManager->get(CustomerRepositoryInterface::class)->save($customer)->getId();
    }
}
