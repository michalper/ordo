<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\ObjectManagerInterface;
use Ordo\Automation\Model\Health\CronQueueHealth;
use PHPUnit\Framework\TestCase;

/**
 * The health check against the real cron_schedule and database queue tables. Stop the queue
 * consumers before running (see AGENTS.md): a running consumer would pick the test's waiting
 * message up before the check counts it.
 */
class CronQueueHealthTest extends TestCase
{
    private static ObjectManagerInterface $objectManager;

    /** @var list<int> */
    private array $scheduleIds = [];

    /** @var list<int> */
    private array $messageIds = [];

    public static function setUpBeforeClass(): void
    {
        require_once BP . '/app/bootstrap.php';
        self::$objectManager = Bootstrap::create(BP, $_SERVER)->getObjectManager();
    }

    protected function tearDown(): void
    {
        $resource = self::$objectManager->get(ResourceConnection::class);
        $connection = $resource->getConnection();
        if ($this->scheduleIds !== []) {
            $connection->delete($resource->getTableName('cron_schedule'), ['schedule_id IN (?)' => $this->scheduleIds]);
        }
        if ($this->messageIds !== []) {
            // queue_message_status rows go with their message (foreign key, ON DELETE CASCADE).
            $connection->delete($resource->getTableName('queue_message'), ['id IN (?)' => $this->messageIds]);
        }
    }

    public function testARecentSuccessfulOrdoJobMeansCronIsRunning(): void
    {
        $this->addCronRun('ordo_automation_run_scheduled_campaign_actions', 'success', 2);

        self::assertFalse(self::$objectManager->create(CronQueueHealth::class)->isCronStalled());
    }

    public function testAnOrdoMessageWaitingTwentyMinutesIsCountedAndAFreshOneIsNot(): void
    {
        $health = self::$objectManager->create(CronQueueHealth::class);
        $before = $health->countStuckQueueMessages();

        $this->addQueueMessage('ordo.automation.campaign.dispatch', 20);
        $this->addQueueMessage('ordo.automation.campaign.dispatch', 1);

        self::assertSame($before + 1, $health->countStuckQueueMessages());
    }

    private function addCronRun(string $jobCode, string $status, int $minutesAgo): void
    {
        $resource = self::$objectManager->get(ResourceConnection::class);
        $finishedAt = gmdate('Y-m-d H:i:s', time() - $minutesAgo * 60);
        $resource->getConnection()->insert($resource->getTableName('cron_schedule'), [
            'job_code' => $jobCode,
            'status' => $status,
            'created_at' => $finishedAt,
            'scheduled_at' => $finishedAt,
            'executed_at' => $finishedAt,
            'finished_at' => $finishedAt,
        ]);
        $this->scheduleIds[] = (int) $resource->getConnection()->lastInsertId();
    }

    private function addQueueMessage(string $queueName, int $minutesAgo): void
    {
        $resource = self::$objectManager->get(ResourceConnection::class);
        $connection = $resource->getConnection();
        $queueId = (int) $connection->fetchOne(
            $connection->select()->from($resource->getTableName('queue'), ['id'])->where('name = ?', $queueName)
        );
        self::assertGreaterThan(0, $queueId, "Queue {$queueName} is not set up in this install.");

        $connection->insert($resource->getTableName('queue_message'), [
            'topic_name' => 'ordo.automation.health.test',
            'body' => '{}',
        ]);
        $messageId = (int) $connection->lastInsertId();
        $this->messageIds[] = $messageId;
        $connection->insert($resource->getTableName('queue_message_status'), [
            'queue_id' => $queueId,
            'message_id' => $messageId,
            'status' => 2,
            'number_of_trials' => 0,
            'updated_at' => gmdate('Y-m-d H:i:s', time() - $minutesAgo * 60),
        ]);
    }
}
