<?php
declare(strict_types=1);

namespace Ordo\Automation\Cron;

use Magento\Framework\App\ResourceConnection;
use Ordo\Automation\Model\Cron\BatchedRowDeleter;
use Ordo\Automation\Model\Cron\CronRunLogger;

/**
 * Deletes survey prompts nothing will read again: answers replaced by a newer one, anonymous
 * answers, and prompts that expired or were shown without an answer.
 *
 * A customer's latest answer to each question stays: segments, campaign conditions and Customer 360
 * read it from here (see docs/adr/0169).
 */
class PruneSurveyPrompts extends AbstractGracePeriodPruneCron
{
    private const int RESPONDED_GRACE_HOURS = 24;
    private const int DELIVERED_UNANSWERED_GRACE_HOURS = 24;

    public function __construct(
        BatchedRowDeleter $batchedRowDeleter,
        CronRunLogger $cronRunLogger,
        private readonly ResourceConnection $resourceConnection
    ) {
        parent::__construct($batchedRowDeleter, $cronRunLogger);
    }

    protected function tableName(): string
    {
        return 'ordo_survey_prompt';
    }

    public function execute(): void
    {
        $deadline = $this->batchedRowDeleter->deadline();
        $deletedResponded = $this->deleteWhere(
            [
                'responded_at IS NOT NULL',
                'responded_at < ?' => date(
                    'Y-m-d H:i:s',
                    strtotime('-' . self::RESPONDED_GRACE_HOURS . ' hours')
                ),
                $this->nobodyReadsTheAnswer(),
            ],
            $deadline
        );

        $deletedExpired = $this->deleteWhere(
            [
                'responded_at IS NULL',
                'delivered_at IS NULL',
                'expires_at IS NOT NULL',
                'expires_at < ?' => date('Y-m-d H:i:s'),
            ],
            $deadline
        );

        // Delivered (shown on-screen) but never answered — the visitor isn't coming back to it,
        // same reasoning as PrunePendingPopups.DELIVERED_GRACE_HOURS for a popup nobody clicked.
        $deletedStaleDelivered = $this->deleteWhere(
            [
                'responded_at IS NULL',
                'delivered_at IS NOT NULL',
                'delivered_at < ?' => date(
                    'Y-m-d H:i:s',
                    strtotime('-' . self::DELIVERED_UNANSWERED_GRACE_HOURS . ' hours')
                ),
            ],
            $deadline
        );

        $this->cronRunLogger->logSummary(sprintf(
            'pruned %d responded, %d expired-undelivered and %d stale delivered-unanswered survey prompts',
            $deletedResponded,
            $deletedExpired,
            $deletedStaleDelivered
        ));
    }

    /**
     * An NPS prompt and a text or choice prompt may ask the same question, and only the first has a
     * score, so a newer answer replaces only one of the same type.
     *
     * The index is named because MySQL otherwise reads the whole table for every answer when its
     * statistics are out of date, for example right after many answers arrived: 100,000 answers
     * then take over 10 minutes instead of a second.
     */
    private function nobodyReadsTheAnswer(): string
    {
        $table = $this->resourceConnection->getTableName($this->tableName());
        $index = $this->resourceConnection->getConnection()->getIndexName($table, ['customer_id']);

        return "({$table}.customer_id IS NULL OR EXISTS ("
            . "SELECT 1 FROM {$table} AS newer FORCE INDEX ({$index})"
            . " WHERE newer.customer_id = {$table}.customer_id"
            . " AND newer.question = {$table}.question"
            . " AND newer.question_type <=> {$table}.question_type"
            . " AND newer.responded_at > {$table}.responded_at))";
    }
}
