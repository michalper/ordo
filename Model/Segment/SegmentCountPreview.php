<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Segment;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\MessageQueue\PublisherInterface;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Ordo\Automation\Model\Queue\SegmentAudienceSizePublisher;

/**
 * Counts the customers for conditions that are on the segment form but not saved. Nothing is counted
 * in the request: it stores the conditions and queues a message for the consumer that also recounts
 * saved segments, so one process does all the counting, one count at a time.
 *
 * There is one row per admin user and a new request replaces it. The token tells the requests apart:
 * a message for a replaced request finds no row and costs one primary-key read. Nothing to prune.
 * See docs/adr/0155.
 */
class SegmentCountPreview
{
    public const string MESSAGE_PREFIX = 'preview:';

    public const string STATUS_QUEUED = 'queued';
    public const string STATUS_RUNNING = 'running';
    public const string STATUS_DONE = 'done';
    public const string STATUS_FAILED = 'failed';

    private const string TABLE = 'ordo_segment_count_preview';

    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly PublisherInterface $publisher,
        private readonly ConditionRowsNormalizer $conditionRowsNormalizer,
        private readonly SegmentMemberResolver $segmentMemberResolver,
        private readonly DateTime $dateTime
    ) {
    }

    /**
     * @param int $segmentId the segment being edited, 0 for a new one
     * @param array<mixed> $definition what the form holds: conditions, condition_logic, website_ids
     * @return string token to ask for the result with
     */
    public function request(int $userId, int $segmentId, array $definition): string
    {
        $token = bin2hex(random_bytes(16));
        $websiteIds = array_filter((array) ($definition['website_ids'] ?? []), is_numeric(...));

        $this->resourceConnection->getConnection()->insertOnDuplicate(
            $this->resourceConnection->getTableName(self::TABLE),
            [
                'user_id' => $userId,
                'token' => $token,
                'definition' => json_encode([
                    'segment_id' => $segmentId,
                    'logic' => ($definition['condition_logic'] ?? 'all') === 'any' ? 'any' : 'all',
                    'website_ids' => array_map(static fn (mixed $id): int => (int) $id, array_values($websiteIds)),
                    'conditions' => $this->conditionRowsNormalizer->normalize(
                        (array) ($definition['conditions'] ?? [])
                    ),
                ]),
                'status' => self::STATUS_QUEUED,
                'size' => null,
                'requested_at' => $this->dateTime->gmtDate(),
            ]
        );
        $this->publisher->publish(
            SegmentAudienceSizePublisher::TOPIC,
            self::MESSAGE_PREFIX . $userId . ':' . $token
        );

        return $token;
    }

    /**
     * @return array{status: string, size: int|null}|null null if a newer request replaced this one
     */
    public function getStatus(int $userId, string $token): ?array
    {
        $row = $this->fetchRow($userId, $token);
        if ($row === null) {
            return null;
        }

        return [
            'status' => is_string($row['status']) ? $row['status'] : self::STATUS_FAILED,
            'size' => is_numeric($row['size']) ? (int) $row['size'] : null,
        ];
    }

    /**
     * Queue consumer side.
     *
     * @param string $message MESSAGE_PREFIX, the admin user's id and the token
     */
    public function count(string $message): void
    {
        [$userId, $token] = array_pad(explode(':', substr($message, strlen(self::MESSAGE_PREFIX)), 2), 2, '');
        $userId = (int) $userId;
        $row = $this->fetchRow($userId, $token);
        // Replaced by a newer request, or delivered again after it was counted.
        if ($row === null || $row['status'] === self::STATUS_DONE) {
            return;
        }

        $this->update($userId, $token, ['status' => self::STATUS_RUNNING]);
        try {
            $size = $this->resolveSize($row['definition']);
        } catch (\Throwable $e) {
            $this->update($userId, $token, ['status' => self::STATUS_FAILED]);
            throw $e;
        }
        $this->update($userId, $token, ['status' => self::STATUS_DONE, 'size' => $size]);
    }

    private function resolveSize(mixed $definition): int
    {
        /** @var array{segment_id: int, logic: string, website_ids: int[],
         *     conditions: array<int, array{type: string, params: string}>} $stored */
        $stored = json_decode(is_string($definition) ? $definition : '', true, 512, JSON_THROW_ON_ERROR);

        $specs = array_map(static function (array $condition): array {
            /** @var array<string, mixed>|null $params */
            $params = json_decode($condition['params'], true);

            return ['type' => $condition['type'], 'params' => $params ?? []];
        }, $stored['conditions']);

        return count($this->segmentMemberResolver->resolveUnsaved(
            $specs,
            $stored['logic'],
            $stored['website_ids'],
            $stored['segment_id']
        ));
    }

    /**
     * @return array<mixed>|null
     */
    private function fetchRow(int $userId, string $token): ?array
    {
        $connection = $this->resourceConnection->getConnection();
        $row = $connection->fetchRow(
            $connection->select()
                ->from(
                    $this->resourceConnection->getTableName(self::TABLE),
                    ['status', 'size', 'definition']
                )
                ->where('user_id = ?', $userId)
                ->where('token = ?', $token)
        );

        return is_array($row) && $row !== [] ? $row : null;
    }

    /**
     * @param array<string, int|string> $data
     */
    private function update(int $userId, string $token, array $data): void
    {
        $this->resourceConnection->getConnection()->update(
            $this->resourceConnection->getTableName(self::TABLE),
            $data,
            ['user_id = ?' => $userId, 'token = ?' => $token]
        );
    }
}
