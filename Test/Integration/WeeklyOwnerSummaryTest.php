<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\ObjectManagerInterface;
use Ordo\Automation\Model\OwnerSummary\WeeklyOwnerSummary;
use PHPUnit\Framework\TestCase;

/**
 * The weekly owner summary against the real outcome log, campaign, order and alert tables. The
 * test week is in 2001, so nothing the install itself logged can land inside it.
 */
class WeeklyOwnerSummaryTest extends TestCase
{
    private const string WEEK_START = '2001-01-01 00:00:00';
    private const string WEEK_END = '2001-01-08 00:00:00';

    private static ObjectManagerInterface $objectManager;

    /** @var list<int> */
    private array $campaignIds = [];

    public static function setUpBeforeClass(): void
    {
        require_once BP . '/app/bootstrap.php';
        self::$objectManager = Bootstrap::create(BP, $_SERVER)->getObjectManager();
    }

    protected function tearDown(): void
    {
        $resource = self::$objectManager->get(ResourceConnection::class);
        $connection = $resource->getConnection();
        $connection->delete($resource->getTableName('ordo_campaign_outcome_log'), ['sent_at < ?' => '2001-02-01']);
        $connection->delete($resource->getTableName('ordo_anomaly_alert'), ['detected_at < ?' => '2001-02-01']);
        if ($this->campaignIds !== []) {
            $connection->delete($resource->getTableName('ordo_campaign'), ['entity_id IN (?)' => $this->campaignIds]);
        }
    }

    public function testTheWeekIsSummedAndTheBestAndWeakestCampaignsAreNamed(): void
    {
        $resource = self::$objectManager->get(ResourceConnection::class);
        $connection = $resource->getConnection();
        $order = $connection->fetchRow(
            $connection->select()->from($resource->getTableName('sales_order'), ['entity_id', 'base_grand_total'])
                ->where('base_grand_total > 0')->limit(1)
        );
        if (!is_array($order)) {
            self::markTestSkipped('Needs at least one order in the database.');
        }

        $strong = $this->campaign('QA summary strong');
        $weak = $this->campaign('QA summary weak');
        $small = $this->campaign('QA summary small');

        // strong: 20 sent, 2 orders. weak: 25 sent, 1 order. small: 3 sent, none - below the
        // minimum, so it can't be named weakest even with the lowest rate.
        $this->sends($strong, 20, 2, (int) $order['entity_id']);
        $this->sends($weak, 25, 1, null);
        $this->sends($small, 3, 0, null);
        // Outside the week, and a holdout row inside it: neither counts.
        $this->sends($strong, 5, 0, null, '2001-01-08 00:00:00');
        $this->sends($weak, 4, 4, null, '2001-01-03 10:00:00', true);

        $connection->insert($resource->getTableName('ordo_anomaly_alert'), [
            'alert_type' => 'campaign_revenue_drop',
            'campaign_id' => $weak,
            'message' => 'QA summary alert inside the week',
            'current_value' => 1,
            'baseline_value' => 2,
            'deviation_percent' => -50,
            'detected_at' => '2001-01-05 08:00:00',
        ]);
        $connection->insert($resource->getTableName('ordo_anomaly_alert'), [
            'alert_type' => 'campaign_revenue_drop',
            'campaign_id' => $weak,
            'message' => 'QA summary alert before the week',
            'current_value' => 1,
            'baseline_value' => 2,
            'deviation_percent' => -50,
            'detected_at' => '2000-12-31 23:59:59',
        ]);

        $summary = self::$objectManager->create(WeeklyOwnerSummary::class)->build(
            new \DateTimeImmutable(self::WEEK_START),
            new \DateTimeImmutable(self::WEEK_END)
        );

        self::assertSame(48, $summary['sent']);
        self::assertSame(3, $summary['converted']);
        self::assertSame(6.3, $summary['conversion_rate']);
        self::assertEqualsWithDelta(2 * (float) $order['base_grand_total'], $summary['revenue'], 0.001);
        self::assertSame('QA summary strong', $summary['best']['name'] ?? null);
        self::assertSame(2, $summary['best']['converted'] ?? null);
        self::assertSame(['name' => 'QA summary weak', 'sent' => 25, 'conversion_rate' => 4.0], $summary['weakest']);
        self::assertContains('QA summary alert inside the week', $summary['alerts']);
        self::assertNotContains('QA summary alert before the week', $summary['alerts']);
    }

    private function campaign(string $name): int
    {
        $resource = self::$objectManager->get(ResourceConnection::class);
        $resource->getConnection()->insert($resource->getTableName('ordo_campaign'), ['name' => $name, 'enabled' => 0]);
        $id = (int) $resource->getConnection()->lastInsertId($resource->getTableName('ordo_campaign'));
        $this->campaignIds[] = $id;

        return $id;
    }

    private function sends(
        int $campaignId,
        int $count,
        int $converted,
        ?int $orderId,
        string $sentAt = '2001-01-03 10:00:00',
        bool $holdout = false
    ): void {
        $resource = self::$objectManager->get(ResourceConnection::class);
        $rows = [];
        for ($i = 0; $i < $count; $i++) {
            $rows[] = [
                'campaign_id' => $campaignId,
                'customer_id' => 900000 + $i,
                'sent_at' => $sentAt,
                'acted_at' => $i < $converted ? $sentAt : null,
                'order_id' => $i < $converted ? $orderId : null,
                'is_holdout' => (int) $holdout,
            ];
        }
        $resource->getConnection()->insertMultiple($resource->getTableName('ordo_campaign_outcome_log'), $rows);
    }
}
