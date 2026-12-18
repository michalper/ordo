<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Health;

use Magento\Framework\App\ResourceConnection;

/**
 * Whether the two things every Ordo feature depends on are actually running: Magento's cron
 * (every reminder, scan and scheduled action is a cron job) and the queue consumers (every
 * campaign trigger is published to a queue and only runs once a consumer picks it up).
 *
 * Both checks read what Magento already records: cron_schedule for finished jobs and, on the
 * database queue driver, queue_message_status for waiting messages. A store on RabbitMQ keeps
 * its messages outside the database, so there the queue check finds nothing to report.
 */
class CronQueueHealth
{
    /** Several Ordo jobs run every 5 minutes, so 30 minutes without one means cron is down. */
    public const int CRON_STALE_AFTER_MINUTES = 30;

    /** A healthy consumer picks a message up within a minute or two. */
    public const int QUEUE_STUCK_AFTER_MINUTES = 15;

    private const string JOB_CODE_PREFIX = 'ordo_automation_';
    private const string QUEUE_NAME_PREFIX = 'ordo.automation.';

    /** Magento\MysqlMq\Model\QueueManagement::MESSAGE_STATUS_NEW / _RETRY_REQUIRED. */
    private const array WAITING_STATUSES = [2, 5];

    public function __construct(
        private readonly ResourceConnection $resourceConnection
    ) {
    }

    /**
     * True when no Ordo cron job finished successfully in the last CRON_STALE_AFTER_MINUTES.
     */
    public function isCronStalled(): bool
    {
        $connection = $this->resourceConnection->getConnection();
        $select = $connection->select()
            ->from($this->resourceConnection->getTableName('cron_schedule'), ['schedule_id'])
            ->where('job_code LIKE ?', self::JOB_CODE_PREFIX . '%')
            ->where('status = ?', 'success')
            ->where('finished_at >= ?', $this->minutesAgo(self::CRON_STALE_AFTER_MINUTES))
            ->limit(1);

        // fetchOne() gives false when there's no such row.
        return (string) $connection->fetchOne($select) === '';
    }

    /**
     * How many Ordo queue messages have waited longer than QUEUE_STUCK_AFTER_MINUTES.
     */
    public function countStuckQueueMessages(): int
    {
        $statusTable = $this->resourceConnection->getTableName('queue_message_status');
        $connection = $this->resourceConnection->getConnection();
        if (!$connection->isTableExists($statusTable)) {
            return 0;
        }

        $select = $connection->select()
            ->from(['s' => $statusTable], ['COUNT(*)'])
            ->joinInner(['q' => $this->resourceConnection->getTableName('queue')], 'q.id = s.queue_id', [])
            ->where('q.name LIKE ?', self::QUEUE_NAME_PREFIX . '%')
            ->where('s.status IN (?)', self::WAITING_STATUSES)
            ->where('s.updated_at < ?', $this->minutesAgo(self::QUEUE_STUCK_AFTER_MINUTES));

        return (int) $connection->fetchOne($select);
    }

    /**
     * Both tables hold UTC times (Magento runs its database session in UTC).
     */
    private function minutesAgo(int $minutes): string
    {
        return gmdate('Y-m-d H:i:s', time() - $minutes * 60);
    }
}
