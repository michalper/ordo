<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\ObjectManagerInterface;
use Ordo\Automation\Cron\PrunePendingPopups;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\Track\TrackerPollReader;
use PHPUnit\Framework\TestCase;

/**
 * Popups queued while a visitor was away: the poll hands out one, holds the rest back until the
 * frequency cap has passed, and never drops them. Real tables, rolled back.
 *
 * Run from the Magento root: vendor/bin/phpunit --bootstrap app/bootstrap.php
 * vendor/michalper/ordo/Test/Integration/PopupCapAppliesAtDeliveryTest.php
 */
class PopupCapAppliesAtDeliveryTest extends TestCase
{
    private static ObjectManagerInterface $objectManager;

    private AdapterInterface $connection;
    private string $table;
    private string $visitorId;

    public static function setUpBeforeClass(): void
    {
        require_once BP . '/app/bootstrap.php';
        self::$objectManager = Bootstrap::create(BP, $_SERVER)->getObjectManager();
    }

    protected function setUp(): void
    {
        $resource = self::$objectManager->get(ResourceConnection::class);
        $this->connection = $resource->getConnection();
        $this->table = $resource->getTableName('ordo_pending_popup');
        $this->visitorId = uniqid('popup-cap-', true);
        $this->connection->beginTransaction();
        foreach (['First', 'Second'] as $headline) {
            $this->connection->insert($this->table, ['visitor_id' => $this->visitorId, 'headline' => $headline]);
        }
    }

    protected function tearDown(): void
    {
        $this->connection->rollBack();
    }

    public function testTheSecondWaitingPopupIsShownOnlyAfterTheCapHasPassed(): void
    {
        self::assertSame('First', $this->poll(24));
        self::assertNull($this->poll(24));

        $this->connection->update(
            $this->table,
            ['delivered_at' => date('Y-m-d H:i:s', time() - 25 * 3600)],
            ['visitor_id = ?' => $this->visitorId, 'delivered_at IS NOT NULL']
        );

        self::assertSame('Second', $this->poll(24));
    }

    public function testWithoutACapEveryWaitingPopupIsShown(): void
    {
        self::assertSame(['First', 'Second', null], [$this->poll(0), $this->poll(0), $this->poll(0)]);
    }

    public function testOnlyAPopupThatWaitedTooLongIsDiscarded(): void
    {
        $this->connection->update(
            $this->table,
            ['created_at' => date('Y-m-d H:i:s', time() - 31 * 86400)],
            ['visitor_id = ?' => $this->visitorId, 'headline = ?' => 'First']
        );

        self::$objectManager->create(PrunePendingPopups::class)->execute();

        self::assertSame(['Second', null], [$this->poll(0), $this->poll(0)]);
    }

    private function poll(int $capHours): ?string
    {
        $config = $this->createStub(Config::class);
        $config->method('isPopupEnabled')->willReturn(true);
        $config->method('getPopupFrequencyCapHours')->willReturn($capHours);

        $result = self::$objectManager->create(TrackerPollReader::class, ['config' => $config])
            ->resolve(null, $this->visitorId);

        return $result['popup']['headline'] ?? null;
    }
}
