<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\ObjectManagerInterface;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Ordo\Automation\Model\Campaign;
use Ordo\Automation\Model\Campaign\ScheduledTriggerScanner;
use Ordo\Automation\Model\CampaignFactory;
use Ordo\Automation\Model\CampaignTrigger;
use Ordo\Automation\Model\CampaignTriggerFactory;
use Ordo\Automation\Model\ResourceModel\Campaign as CampaignResource;
use Ordo\Automation\Model\ResourceModel\Campaign\Trigger as CampaignTriggerResource;
use PHPUnit\Framework\TestCase;

/**
 * Real DI/DB coverage for a recurring_schedule minute that isn't on the scan cron's own 5-minute
 * grid: a real campaign with a "7 9 * * *" trigger, scanned by the real scanner at the 09:10,
 * 09:15 and next-day 09:10 ticks, checked through the real fire-tracking row
 * (ordo_campaign_scheduled_trigger_state) the scanner writes. Plus the store-timezone reading of
 * the expression: "0 8 * * 1" in a Warsaw store fires at 07:00 UTC on a winter Monday.
 *
 * Run from the Magento root: vendor/bin/phpunit --bootstrap app/bootstrap.php
 * vendor/michalper/ordo/Test/Integration/ScheduledTriggerCatchUpTest.php
 */
class ScheduledTriggerCatchUpTest extends TestCase
{
    private static ObjectManagerInterface $objectManager;

    private ?int $campaignId = null;

    public static function setUpBeforeClass(): void
    {
        require_once BP . '/app/bootstrap.php';
        $bootstrap = Bootstrap::create(BP, $_SERVER);
        self::$objectManager = $bootstrap->getObjectManager();
        self::$objectManager->get(\Magento\Framework\App\State::class)->setAreaCode('adminhtml');
    }

    protected function tearDown(): void
    {
        if ($this->campaignId === null) {
            return;
        }

        $campaignResource = self::$objectManager->get(CampaignResource::class);
        /** @var Campaign $campaign */
        $campaign = self::$objectManager->get(CampaignFactory::class)->create();
        $campaignResource->load($campaign, $this->campaignId);
        if ($campaign->getId()) {
            $campaignResource->delete($campaign);
        }
        $this->campaignId = null;
    }

    public function testAMinuteOffTheFiveMinuteGridFiresOnceAtTheNextTickAndAgainTheNextDay(): void
    {
        $this->campaignId = $this->createCampaignWithRecurringTrigger('7 9 * * *');
        $scanner = $this->scannerInStoreTimezone('UTC');

        $scanner->scan($this->utc('2026-12-15 09:10:00'));
        self::assertSame('2026-12-15 09:10:00', $this->lastFiredAt(), 'fires at the first tick after 09:07');

        $scanner->scan($this->utc('2026-12-15 09:15:00'));
        self::assertSame('2026-12-15 09:10:00', $this->lastFiredAt(), 'not fired again for the same 09:07');

        $scanner->scan($this->utc('2026-12-16 09:10:00'));
        self::assertSame('2026-12-16 09:10:00', $this->lastFiredAt(), 'fires again the next day');
    }

    public function testTheExpressionIsMatchedOnTheStoreClock(): void
    {
        $this->campaignId = $this->createCampaignWithRecurringTrigger('0 8 * * 1');
        $scanner = $this->scannerInStoreTimezone('Europe/Warsaw');

        $scanner->scan($this->utc('2026-12-14 08:00:00'));
        self::assertNull($this->lastFiredAt(), '08:00 UTC is already 09:00 in Warsaw - no match');

        $scanner->scan($this->utc('2026-12-14 07:00:00'));
        self::assertSame('2026-12-14 07:00:00', $this->lastFiredAt(), 'Monday 08:00 Warsaw is 07:00 UTC');
    }

    /**
     * The real scanner and its real DB/DI wiring, with only the store timezone pinned - the
     * sandbox's own store timezone setting must not decide what these tests expect.
     */
    private function scannerInStoreTimezone(string $storeTimezone): ScheduledTriggerScanner
    {
        $timezone = $this->createStub(TimezoneInterface::class);
        $timezone->method('getConfigTimezone')->willReturn($storeTimezone);

        return self::$objectManager->create(ScheduledTriggerScanner::class, ['timezone' => $timezone]);
    }

    private function createCampaignWithRecurringTrigger(string $cronExpression): int
    {
        /** @var Campaign $campaign */
        $campaign = self::$objectManager->get(CampaignFactory::class)->create();
        $campaign->setName('Recurring catch-up test ' . uniqid('', true));
        $campaign->setEnabled(true);
        self::$objectManager->get(CampaignResource::class)->save($campaign);
        $campaignId = (int) $campaign->getEntityId();

        /** @var CampaignTrigger $trigger */
        $trigger = self::$objectManager->get(CampaignTriggerFactory::class)->create();
        $trigger->setData([
            'campaign_id' => $campaignId,
            'trigger_event' => 'recurring_schedule',
            'params' => json_encode(['cron_expression' => $cronExpression]),
        ]);
        self::$objectManager->get(CampaignTriggerResource::class)->save($trigger);

        return $campaignId;
    }

    private function lastFiredAt(): ?string
    {
        $resource = self::$objectManager->get(ResourceConnection::class);
        $connection = $resource->getConnection();
        $value = $connection->fetchOne(
            $connection->select()
                ->from($resource->getTableName('ordo_campaign_scheduled_trigger_state'), ['last_fired_at'])
                ->where('campaign_id = ?', $this->campaignId)
                ->where('trigger_event = ?', 'recurring_schedule')
        );

        return $value === false ? null : (string) $value;
    }

    private function utc(string $dateTime): \DateTimeImmutable
    {
        return new \DateTimeImmutable($dateTime, new \DateTimeZone('UTC'));
    }
}
