<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\BackgroundJob;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Stdlib\DateTime\DateTime;

/**
 * The lock and status of a store-wide admin "run now" job (Model\Queue\BackgroundJobPublisher /
 * BackgroundJobConsumer): one ordo_background_job row per job code, flipped idle -> queued ->
 * running -> idle with single conditional UPDATEs, so only one caller ever wins a transition - ten
 * clicks or two admins publish one message. Same shape as Model\Segment\AudienceSizeRecountState
 * (ADR 0113), just keyed by job code instead of a segment row.
 *
 * A queued/running status older than STALE_AFTER_SECONDS counts as idle again (a consumer that
 * died mid-run must not lock the job forever). A job that finished within COOLDOWN_SECONDS is not
 * queued again - the admin sees the result that is already there.
 */
class BackgroundJobState
{
    public const string STATUS_IDLE = 'idle';
    public const string STATUS_QUEUED = 'queued';
    public const string STATUS_RUNNING = 'running';

    public const int COOLDOWN_SECONDS = 300;
    public const int STALE_AFTER_SECONDS = 3600;

    private const string TABLE = 'ordo_background_job';
    private const int MAX_RESULT_LENGTH = 255;

    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly DateTime $dateTime
    ) {
    }

    /**
     * idle -> queued, unless already queued/running or finished within the cooldown.
     *
     * @return bool true only for the one caller that should publish the job message
     */
    public function requestRun(string $jobCode): bool
    {
        $connection = $this->resourceConnection->getConnection();
        // The row exists from the first request on; a no-op when it already does.
        $connection->insertOnDuplicate(
            $this->resourceConnection->getTableName(self::TABLE),
            ['job_code' => $jobCode, 'status' => self::STATUS_IDLE],
            ['job_code']
        );

        return $this->transition($jobCode, self::STATUS_QUEUED, [
            $connection->quoteInto('status = ?', self::STATUS_IDLE)
                . ' OR ' . $connection->quoteInto('requested_at < ?', $this->staleBefore()),
            'finished_at IS NULL OR ' . $connection->quoteInto(
                'finished_at < ?',
                $this->dateTime->gmtDate(null, $this->dateTime->gmtTimestamp() - self::COOLDOWN_SECONDS)
            ),
        ]);
    }

    /**
     * queued -> running for the queue consumer. A stale running status is taken over too (the
     * message was redelivered after the consumer that claimed it died).
     */
    public function claimQueued(string $jobCode): bool
    {
        $connection = $this->resourceConnection->getConnection();

        return $this->transition($jobCode, self::STATUS_RUNNING, [
            $connection->quoteInto('status = ?', self::STATUS_QUEUED)
                . ' OR ' . $connection->quoteInto('requested_at < ?', $this->staleBefore()),
        ]);
    }

    /**
     * idle -> running for a scheduled (cron) run of the same work, so it never overlaps an admin
     * "run now" that is queued or running, nor the other way round. No cooldown: the schedule
     * decides when to run. Release with release() - a scheduled run records no result, so the
     * status next to the admin button keeps showing the last run started from that page.
     *
     * @return bool false when the job is queued or running already - skip this scheduled run
     */
    public function claimForScheduledRun(string $jobCode): bool
    {
        $connection = $this->resourceConnection->getConnection();
        $connection->insertOnDuplicate(
            $this->resourceConnection->getTableName(self::TABLE),
            ['job_code' => $jobCode, 'status' => self::STATUS_IDLE],
            ['job_code']
        );

        return $this->transition($jobCode, self::STATUS_RUNNING, [
            $connection->quoteInto('status = ?', self::STATUS_IDLE)
                . ' OR ' . $connection->quoteInto('requested_at < ?', $this->staleBefore()),
        ]);
    }

    /**
     * Stores the run's result and releases the lock in one UPDATE.
     */
    public function finish(string $jobCode, string $result): void
    {
        $this->update($jobCode, [
            'status' => self::STATUS_IDLE,
            'requested_at' => null,
            'finished_at' => $this->dateTime->gmtDate(),
            'last_result' => mb_substr($result, 0, self::MAX_RESULT_LENGTH),
        ]);
    }

    /**
     * Releases the lock without recording a run (the message could not be published).
     */
    public function release(string $jobCode): void
    {
        $this->update($jobCode, ['status' => self::STATUS_IDLE, 'requested_at' => null]);
    }

    /**
     * One primary-key read - backs the admin page's status polling.
     *
     * @return array{status: string, finished_at: string|null, result: string|null}
     */
    public function getStatus(string $jobCode): array
    {
        $connection = $this->resourceConnection->getConnection();
        $row = $connection->fetchRow(
            $connection->select()
                ->from(
                    $this->resourceConnection->getTableName(self::TABLE),
                    ['status', 'requested_at', 'finished_at', 'last_result']
                )
                ->where('job_code = ?', $jobCode)
        );
        $row = is_array($row) ? $row : [];

        $status = $row['status'] ?? null;
        $requestedAt = $row['requested_at'] ?? null;
        $finishedAt = $row['finished_at'] ?? null;
        $result = $row['last_result'] ?? null;

        return [
            'status' => $this->effectiveStatus(
                is_string($status) ? $status : '',
                is_string($requestedAt) ? $requestedAt : null
            ),
            'finished_at' => is_string($finishedAt) ? $finishedAt : null,
            'result' => is_string($result) ? $result : null,
        ];
    }

    /**
     * The status as callers should treat it: a queued/running status past STALE_AFTER_SECONDS
     * is idle again.
     */
    private function effectiveStatus(string $status, ?string $requestedAt): string
    {
        $isPending = in_array($status, [self::STATUS_QUEUED, self::STATUS_RUNNING], true);

        // A missing timestamp (null) never compares as recent.
        return $isPending && $requestedAt >= $this->staleBefore()
            ? $status
            : self::STATUS_IDLE;
    }

    /**
     * @param string[] $conditions extra WHERE conditions, each a complete, already quoted expression
     */
    private function transition(string $jobCode, string $toStatus, array $conditions): bool
    {
        $connection = $this->resourceConnection->getConnection();
        $where = [$connection->quoteInto('job_code = ?', $jobCode)];
        foreach ($conditions as $condition) {
            $where[] = '(' . $condition . ')';
        }

        return $connection->update(
            $this->resourceConnection->getTableName(self::TABLE),
            ['status' => $toStatus, 'requested_at' => $this->dateTime->gmtDate()],
            $where
        ) > 0;
    }

    /**
     * @param array<string, string|null> $data
     */
    private function update(string $jobCode, array $data): void
    {
        $connection = $this->resourceConnection->getConnection();
        $connection->update(
            $this->resourceConnection->getTableName(self::TABLE),
            $data,
            [$connection->quoteInto('job_code = ?', $jobCode)]
        );
    }

    private function staleBefore(): string
    {
        return $this->dateTime->gmtDate(null, $this->dateTime->gmtTimestamp() - self::STALE_AFTER_SECONDS);
    }
}
