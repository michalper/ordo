<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\ObjectManagerInterface;
use Ordo\Automation\Cron\RecalculateReorderCyclesNightly;
use Ordo\Automation\Model\BackgroundJob\ReorderCycleRecalculationJob;
use Ordo\Automation\Model\Queue\BackgroundJobConsumer;
use Ordo\Automation\Model\Queue\BackgroundJobPublisher;
use PHPUnit\Framework\TestCase;

/**
 * Real-database coverage of the queued "Recalculate Now" for reorder cycles: repeated requests
 * publish one queue message (the ordo_background_job row is the lock), the consumer wired in
 * di.xml runs the real recalculation and stores its result, a run that just finished is not
 * queued again, and a stuck queued/running status recovers after the stale timeout. The consumer
 * is invoked directly with the message body (the queue round trip itself is the same Magento
 * wiring SegmentBulkActionQueueWiringTest covers).
 *
 * Stop the supervisord consumers first (AGENTS.md), or the background consumer may run this
 * test's message before it does. Restores the job row as it was.
 */
class ReorderCycleRecalculateQueuedTest extends TestCase
{
    private const string CODE = ReorderCycleRecalculationJob::CODE;

    private static ObjectManagerInterface $objectManager;

    private ResourceConnection $resourceConnection;

    /** @var array<string, mixed>|null */
    private ?array $previousRow = null;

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
        $row = $this->row();
        $this->previousRow = $row === [] ? null : $row;
        $this->connection()->delete($this->table(), ['job_code = ?' => self::CODE]);
    }

    protected function tearDown(): void
    {
        $this->connection()->delete($this->resourceConnection->getTableName('queue_message'), [
            'topic_name = ?' => BackgroundJobPublisher::TOPIC,
            // The DB queue stores the string message JSON-encoded.
            'body = ?' => json_encode(self::CODE),
        ]);
        $this->connection()->delete($this->table(), ['job_code = ?' => self::CODE]);
        if ($this->previousRow !== null) {
            $this->connection()->insert($this->table(), $this->previousRow);
        }
    }

    public function testRepeatedRequestsQueueOneRunAndTheConsumerStoresItsResult(): void
    {
        $publisher = self::$objectManager->get(BackgroundJobPublisher::class);
        $messagesBefore = $this->queuedMessageCount();

        $queued = 0;
        for ($i = 0; $i < 10; $i++) {
            $queued += $publisher->request(self::CODE) ? 1 : 0;
        }

        self::assertSame(1, $queued);
        self::assertSame($messagesBefore + 1, $this->queuedMessageCount());
        self::assertSame('queued', $this->row()['status']);

        self::$objectManager->get(BackgroundJobConsumer::class)->execute(self::CODE);

        $row = $this->row();
        self::assertSame('idle', $row['status']);
        self::assertNull($row['requested_at']);
        self::assertNotNull($row['finished_at']);
        self::assertMatchesRegularExpression('/^Recalculated \d+ reorder cycle\(s\)\.$/', (string) $row['last_result']);

        // Just finished: not queued again. A redelivered message finds the job idle and does nothing.
        self::assertFalse($publisher->request(self::CODE));
        $this->setColumns(['last_result' => 'marker']);
        self::$objectManager->get(BackgroundJobConsumer::class)->execute(self::CODE);
        self::assertSame('marker', $this->row()['last_result']);

        // After the cooldown it can be queued again.
        $this->setColumns(['finished_at' => gmdate('Y-m-d H:i:s', time() - 360)]);
        self::assertTrue($publisher->request(self::CODE));
    }

    public function testAStuckQueuedOrRunningStatusRecoversAfterTheStaleTimeout(): void
    {
        $publisher = self::$objectManager->get(BackgroundJobPublisher::class);
        self::assertTrue($publisher->request(self::CODE));

        $this->setColumns(['status' => 'running', 'requested_at' => gmdate('Y-m-d H:i:s', time() - 60)]);
        self::assertFalse($publisher->request(self::CODE));

        $this->setColumns(['requested_at' => gmdate('Y-m-d H:i:s', time() - 3700)]);
        self::assertTrue($publisher->request(self::CODE));
    }

    /**
     * The nightly cron takes the same lock: it skips while a "Recalculate Now" is queued, and when
     * it runs it leaves the job idle with the last admin run's result untouched.
     */
    public function testTheNightlyRunSkipsWhileQueuedAndOtherwiseKeepsTheAdminResult(): void
    {
        $publisher = self::$objectManager->get(BackgroundJobPublisher::class);
        $nightly = self::$objectManager->get(RecalculateReorderCyclesNightly::class);
        self::assertTrue($publisher->request(self::CODE));
        $queuedAt = $this->row()['requested_at'];

        $nightly->execute();

        self::assertSame('queued', $this->row()['status']);
        self::assertSame($queuedAt, $this->row()['requested_at']);
        self::assertSame(
            'Ordo_Automation: skipped the reorder cycle recalculation: one started from the admin is queued or running.',
            $this->latestCronRunMessage()
        );

        $this->setColumns(['status' => 'idle', 'requested_at' => null, 'last_result' => 'admin result']);
        $nightly->execute();

        $row = $this->row();
        self::assertSame('idle', $row['status']);
        self::assertNull($row['requested_at']);
        self::assertSame('admin result', $row['last_result']);
        self::assertMatchesRegularExpression(
            '/^Ordo_Automation: recalculated \d+ reorder cycles\.$/',
            $this->latestCronRunMessage()
        );
    }

    private function latestCronRunMessage(): string
    {
        return (string) $this->connection()->fetchOne(
            $this->connection()->select()
                ->from($this->resourceConnection->getTableName('ordo_cron_run_log'), ['message'])
                ->order('entity_id DESC')
                ->limit(1)
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function row(): array
    {
        $row = $this->connection()->fetchRow(
            $this->connection()->select()->from($this->table())->where('job_code = ?', self::CODE)
        );

        return is_array($row) ? $row : [];
    }

    /**
     * @param array<string, string> $columns
     */
    private function setColumns(array $columns): void
    {
        $this->connection()->update($this->table(), $columns, ['job_code = ?' => self::CODE]);
    }

    private function queuedMessageCount(): int
    {
        return (int) $this->connection()->fetchOne(
            $this->connection()->select()
                ->from($this->resourceConnection->getTableName('queue_message'), ['COUNT(*)'])
                ->where('topic_name = ?', BackgroundJobPublisher::TOPIC)
                ->where('body = ?', json_encode(self::CODE))
        );
    }

    private function table(): string
    {
        return $this->resourceConnection->getTableName('ordo_background_job');
    }

    private function connection(): \Magento\Framework\DB\Adapter\AdapterInterface
    {
        return $this->resourceConnection->getConnection();
    }
}
