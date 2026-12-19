<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\Config;
use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\ObjectManagerInterface;
use Ordo\Automation\Model\BackgroundJob\ProductFeedRefreshJob;
use Ordo\Automation\Model\Queue\BackgroundJobConsumer;
use Ordo\Automation\Model\Queue\BackgroundJobPublisher;
use PHPUnit\Framework\TestCase;

/**
 * Real-database coverage of the queued product feed "Refresh Now": repeated requests publish one
 * queue message, and the background job consumer wired in di.xml runs the real feed refresh for
 * every store (one ordo_product_feed_run_log row per generated store/format, as the synchronous
 * refresh wrote before) and stores its one-line summary. The shared queue/lock behaviour itself
 * (cooldown, stale recovery) is covered by ReorderCycleRecalculateQueuedTest.
 *
 * Enables the Google Merchant shopping feed at default scope for the run and restores it, plus the
 * job row, afterwards. Stop the supervisord consumers first (AGENTS.md).
 */
class ProductFeedRefreshQueuedTest extends TestCase
{
    private const string CODE = ProductFeedRefreshJob::CODE;
    private const string FEED_ENABLED_PATH = 'ordo_integrations/shopping_feed/enabled';

    private static ObjectManagerInterface $objectManager;

    private ResourceConnection $resourceConnection;

    /** @var array<string, mixed>|null */
    private ?array $previousJobRow = null;

    private string|false $previousFeedEnabled = false;

    public static function setUpBeforeClass(): void
    {
        require_once BP . '/app/bootstrap.php';
        $bootstrap = Bootstrap::create(BP, $_SERVER);
        self::$objectManager = $bootstrap->getObjectManager();
        self::$objectManager->get(\Magento\Framework\App\State::class)->setAreaCode('adminhtml');
    }

    protected function setUp(): void
    {
        $this->resourceConnection = self::$objectManager->get(ResourceConnection::class);
        $row = $this->connection()->fetchRow(
            $this->connection()->select()->from($this->jobTable())->where('job_code = ?', self::CODE)
        );
        $this->previousJobRow = is_array($row) ? $row : null;
        $this->connection()->delete($this->jobTable(), ['job_code = ?' => self::CODE]);

        $this->previousFeedEnabled = $this->connection()->fetchOne(
            $this->connection()->select()
                ->from($this->resourceConnection->getTableName('core_config_data'), ['value'])
                ->where('path = ?', self::FEED_ENABLED_PATH)
                ->where('scope = ?', 'default')
                ->where('scope_id = ?', 0)
        );
        $this->setFeedEnabled('1');
    }

    protected function tearDown(): void
    {
        $this->connection()->delete($this->resourceConnection->getTableName('queue_message'), [
            'topic_name = ?' => BackgroundJobPublisher::TOPIC,
            'body = ?' => json_encode(self::CODE),
        ]);
        $this->connection()->delete($this->jobTable(), ['job_code = ?' => self::CODE]);
        if ($this->previousJobRow !== null) {
            $this->connection()->insert($this->jobTable(), $this->previousJobRow);
        }

        $this->setFeedEnabled($this->previousFeedEnabled === false ? null : $this->previousFeedEnabled);
    }

    public function testRepeatedRequestsQueueOneRefreshAndTheConsumerRunsItForEveryStore(): void
    {
        $publisher = self::$objectManager->get(BackgroundJobPublisher::class);

        $queued = 0;
        for ($i = 0; $i < 5; $i++) {
            $queued += $publisher->request(self::CODE) ? 1 : 0;
        }
        self::assertSame(1, $queued);

        $runLogBefore = $this->runLogMaxId();
        self::$objectManager->get(BackgroundJobConsumer::class)->execute(self::CODE);

        $row = $this->connection()->fetchRow(
            $this->connection()->select()->from($this->jobTable())->where('job_code = ?', self::CODE)
        );
        self::assertIsArray($row);
        self::assertSame('idle', $row['status']);
        self::assertMatchesRegularExpression(
            '/^Refreshed (\d+) store\/format feed\(s\): \d+ product\(s\) total\.$/',
            (string) $row['last_result']
        );
        preg_match('/^Refreshed (\d+) /', (string) $row['last_result'], $matches);

        $storeCount = (int) $this->connection()->fetchOne(
            $this->connection()->select()
                ->from($this->resourceConnection->getTableName('store'), ['COUNT(*)'])
                ->where('store_id > 0')
        );
        self::assertSame($storeCount, (int) $matches[1]);
        self::assertSame($storeCount, $this->successfulRunLogRowsSince($runLogBefore));
    }

    private function setFeedEnabled(?string $value): void
    {
        $writer = self::$objectManager->get(WriterInterface::class);
        if ($value === null) {
            $writer->delete(self::FEED_ENABLED_PATH);
        } else {
            $writer->save(self::FEED_ENABLED_PATH, $value);
        }
        self::$objectManager->get(Config::class)->clean();
    }

    private function runLogMaxId(): int
    {
        return (int) $this->connection()->fetchOne(
            $this->connection()->select()
                ->from($this->resourceConnection->getTableName('ordo_product_feed_run_log'), ['MAX(entity_id)'])
        );
    }

    private function successfulRunLogRowsSince(int $entityId): int
    {
        return (int) $this->connection()->fetchOne(
            $this->connection()->select()
                ->from($this->resourceConnection->getTableName('ordo_product_feed_run_log'), ['COUNT(*)'])
                ->where('entity_id > ?', $entityId)
                ->where('feed_code = ?', 'google_merchant')
                ->where('status = ?', 'success')
        );
    }

    private function jobTable(): string
    {
        return $this->resourceConnection->getTableName('ordo_background_job');
    }

    private function connection(): \Magento\Framework\DB\Adapter\AdapterInterface
    {
        return $this->resourceConnection->getConnection();
    }
}
