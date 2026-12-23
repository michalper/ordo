<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Segment;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Stdlib\DateTime\DateTime;

/**
 * The per-segment lock every audience-size recount path goes through - the admin's on-demand
 * request (Model\Queue\SegmentAudienceSizePublisher), the queue consumer that does the counting
 * (Model\Queue\SegmentAudienceSizeConsumer) and the hourly cron (Cron\RecalculateSegmentAudienceSizes).
 * The lock is ordo_segment.audience_size_status itself (idle -> queued -> running -> idle), flipped
 * with a single conditional UPDATE so only one caller ever wins a transition: ten rapid clicks
 * publish one message, and the cron never counts a segment the consumer is already counting.
 *
 * A queued/running status older than STALE_AFTER_SECONDS counts as idle again - a consumer that
 * died mid-recount (deploy, OOM) must not lock the segment forever.
 *
 * COOLDOWN_SECONDS: a segment counted that recently is not counted again on request or by the
 * cron - the stored number is returned instead. Saving the segment clears
 * audience_size_computed_at (Model\Segment\SegmentSaveProcessor), so a definition change is never
 * answered with a count of the old conditions.
 */
class AudienceSizeRecountState
{
    public const STATUS_IDLE = 'idle';
    public const STATUS_QUEUED = 'queued';
    public const STATUS_RUNNING = 'running';

    public const COOLDOWN_SECONDS = 300;
    public const STALE_AFTER_SECONDS = 1800;

    private const string TABLE = 'ordo_segment';

    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly DateTime $dateTime
    ) {
    }

    /**
     * idle -> queued, unless already queued/running or counted within the cooldown.
     *
     * @return bool true only for the one caller that should publish the recount message.
     */
    public function requestRecount(int $segmentId): bool
    {
        return $this->transition($segmentId, self::STATUS_QUEUED, [$this->idleOrStale(), $this->notFresh()]);
    }

    /**
     * -> running for the hourly cron and a segment blast: skips segments being counted elsewhere or
     * counted within the cooldown. A segment waiting in the queue is taken over, so a consumer that
     * doesn't run can't hold it back; the message then finds nothing left to do.
     */
    public function claimForCron(int $segmentId): bool
    {
        return $this->transition($segmentId, self::STATUS_RUNNING, [$this->notRunningOrStale(), $this->notFresh()]);
    }

    /**
     * queued -> running for the queue consumer. A stale running status is taken over too (the
     * message was redelivered after the consumer that claimed it died).
     */
    public function claimQueued(int $segmentId): bool
    {
        $connection = $this->resourceConnection->getConnection();

        return $this->transition($segmentId, self::STATUS_RUNNING, [
            $connection->quoteInto('audience_size_status = ?', self::STATUS_QUEUED)
                . ' OR ' . $connection->quoteInto('audience_size_requested_at < ?', $this->staleBefore()),
        ]);
    }

    /**
     * Stores the new count and releases the lock in one UPDATE.
     */
    public function storeAndRelease(int $segmentId, int $size, string $computedAt): void
    {
        $this->update($segmentId, [
            'estimated_audience_size' => $size,
            'audience_size_computed_at' => $computedAt,
            'audience_size_status' => self::STATUS_IDLE,
            'audience_size_requested_at' => null,
        ]);
    }

    public function release(int $segmentId): void
    {
        $this->update($segmentId, [
            'audience_size_status' => self::STATUS_IDLE,
            'audience_size_requested_at' => null,
        ]);
    }

    /**
     * One primary-key read, no resolving - backs the edit page's status polling.
     *
     * @return array{status: string, size: int|null, computed_at: string|null}|null null if the
     *   segment does not exist.
     */
    public function getStatus(int $segmentId): ?array
    {
        $connection = $this->resourceConnection->getConnection();
        $row = $connection->fetchRow(
            $connection->select()
                ->from(
                    $this->resourceConnection->getTableName(self::TABLE),
                    [
                        'estimated_audience_size',
                        'audience_size_computed_at',
                        'audience_size_status',
                        'audience_size_requested_at',
                    ]
                )
                ->where('entity_id = ?', $segmentId)
        );

        if (!is_array($row)) {
            return null;
        }

        $size = $row['estimated_audience_size'] ?? null;
        $computedAt = $row['audience_size_computed_at'] ?? null;
        $status = $row['audience_size_status'] ?? null;
        $requestedAt = $row['audience_size_requested_at'] ?? null;

        return [
            'status' => $this->effectiveStatus(
                is_string($status) ? $status : '',
                is_string($requestedAt) ? $requestedAt : null
            ),
            'size' => is_numeric($size) ? (int) $size : null,
            'computed_at' => is_string($computedAt) ? $computedAt : null,
        ];
    }

    /**
     * The status as callers should treat it: a queued/running status past STALE_AFTER_SECONDS
     * is idle again.
     */
    public function effectiveStatus(string $status, ?string $requestedAt): string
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
    private function transition(int $segmentId, string $toStatus, array $conditions): bool
    {
        $connection = $this->resourceConnection->getConnection();
        $where = [$connection->quoteInto('entity_id = ?', $segmentId)];
        foreach ($conditions as $condition) {
            $where[] = '(' . $condition . ')';
        }

        return $connection->update(
            $this->resourceConnection->getTableName(self::TABLE),
            [
                'audience_size_status' => $toStatus,
                'audience_size_requested_at' => $this->dateTime->gmtDate(),
            ],
            $where
        ) > 0;
    }

    /**
     * @param array<string, int|string|null> $data
     */
    private function update(int $segmentId, array $data): void
    {
        $connection = $this->resourceConnection->getConnection();
        $connection->update(
            $this->resourceConnection->getTableName(self::TABLE),
            $data,
            [$connection->quoteInto('entity_id = ?', $segmentId)]
        );
    }

    private function idleOrStale(): string
    {
        $connection = $this->resourceConnection->getConnection();

        return $connection->quoteInto('audience_size_status = ?', self::STATUS_IDLE)
            . ' OR ' . $connection->quoteInto('audience_size_requested_at < ?', $this->staleBefore());
    }

    private function notRunningOrStale(): string
    {
        $connection = $this->resourceConnection->getConnection();

        return $connection->quoteInto('audience_size_status <> ?', self::STATUS_RUNNING)
            . ' OR ' . $connection->quoteInto('audience_size_requested_at < ?', $this->staleBefore());
    }

    private function notFresh(): string
    {
        $connection = $this->resourceConnection->getConnection();

        // No stored membership (docs/adr/0117) counts as not fresh either - e.g. right after the
        // upgrade that added it, when the audience size itself was counted minutes ago.
        return 'audience_size_computed_at IS NULL OR members_computed_at IS NULL OR '
            . $connection->quoteInto(
                'audience_size_computed_at < ?',
                $this->dateTime->gmtDate(null, $this->dateTime->gmtTimestamp() - self::COOLDOWN_SECONDS)
            );
    }

    private function staleBefore(): string
    {
        return $this->dateTime->gmtDate(null, $this->dateTime->gmtTimestamp() - self::STALE_AFTER_SECONDS);
    }
}
