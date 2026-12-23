<?php
declare(strict_types=1);

namespace Ordo\Automation\Cron;

use Magento\Framework\Model\AbstractModel;
use Magento\Framework\Model\ResourceModel\Db\AbstractDb;
use Ordo\Automation\Model\Cron\CronRunLogger;
use Ordo\Automation\Model\Cron\RunTimeBudget;
use Ordo\Automation\Model\ResourceModel\RetryRowResourceInterface;
use Ordo\Automation\Model\RetryRecordInterface;

/**
 * Shared claim/attempt/reschedule skeleton for the three persisted-retry crons
 * (RetryFailedCampaignActions, RetryFailedMessageSends, RetryFailedPushSends). ADRs 0003/0004
 * keep their tables and retry units separate, but the loop around them is deliberately identical
 * (ADR 0010): claim each due row atomically (the claim bumps next_retry_at forward, see
 * ResourceModel\ClaimsRetryRowTrait), re-attempt it, delete it on success, and on another failure
 * record attempts/last_error, correct next_retry_at to the real backoff delay and count rows
 * whose retry budget is now exhausted. Once attempts reaches the cron's max the row is left in
 * place - Collection::addDueFilter() excludes it from future selection, so it becomes a permanent
 * dead letter for manual investigation rather than being retried forever. Only what a single
 * attempt means - and the labels/limits around it - differs per cron, so that's all a subclass
 * supplies.
 *
 * A run reads due rows a page at a time (PAGE_SIZE, keyset by id), stops once it has run for
 * TIME_BUDGET_SECONDS, and stops retrying a channel (channelOf()) for the rest of the run after
 * MAX_CONSECUTIVE_CHANNEL_FAILURES failures in a row - a provider that is down gets a handful of
 * calls per run instead of one per backlogged row. Rows not attempted stay due for the next run.
 *
 * @template TRetry of AbstractModel&RetryRecordInterface
 */
abstract class AbstractRetryFailedCron
{
    public const int PAGE_SIZE = 200;

    public const int TIME_BUDGET_SECONDS = 240;

    public const int MAX_CONSECUTIVE_CHANNEL_FAILURES = 10;

    /**
     * Whether the last retryOne() call's attempt threw (a real provider failure, as opposed to a
     * lost claim, a drop or a dead letter) - feeds the per-channel failure streak.
     */
    private bool $lastAttemptFailed = false;

    public function __construct(
        private readonly AbstractDb&RetryRowResourceInterface $retryResource,
        private readonly CronRunLogger $cronRunLogger,
        private readonly RunTimeBudget $runTimeBudget
    ) {
    }

    /**
     * @return iterable<TRetry> one page of rows due for another try right now, after $afterId -
     *   this cron's own collection with addDueFilter() applied against its own max attempts.
     */
    abstract protected function dueRetries(string $now, int $afterId, int $pageSize): iterable;

    /**
     * Which provider a row's attempt goes to, for the consecutive-failure stop. One channel per
     * cron unless a cron's rows go to different providers.
     *
     * @param TRetry $retry
     */
    protected function channelOf(AbstractModel&RetryRecordInterface $retry): string
    {
        return '';
    }

    /**
     * @return string when the attempt after this one would run - this cron's own queue's backoff.
     */
    abstract protected function nextRetryAt(int $attemptNumber): string;

    /**
     * Re-attempts one claimed row. Throw to hit the reschedule/backoff path; return an outcome
     * for everything that must not count as a retryable failure (see RetryAttemptOutcome).
     *
     * @param TRetry $retry
     */
    abstract protected function attempt(AbstractModel&RetryRecordInterface $retry): RetryAttemptOutcome;

    /**
     * @param TRetry $retry
     * @return string what failed, for CronRunLogger::logFailure().
     */
    abstract protected function failureLabel(AbstractModel&RetryRecordInterface $retry, int $attemptNumber): string;

    /**
     * @return int the retry budget (this cron's own MAX_ATTEMPTS - kept a per-class public
     *   constant since tests and operators reference each cron's own value).
     */
    abstract protected function maxAttempts(): int;

    /**
     * @return string the run summary's noun phrase, e.g. 'campaign action(s)'.
     */
    abstract protected function subjectLabel(): string;

    public function execute(): void
    {
        $now = date('Y-m-d H:i:s');

        $deadline = $this->runTimeBudget->deadline(self::TIME_BUDGET_SECONDS);

        $succeeded = 0;
        $exhausted = 0;
        $skipped = 0;
        $outOfTime = false;
        /** @var array<string, int> $failureStreaks */
        $failureStreaks = [];
        $afterId = 0;
        do {
            $pageRows = 0;
            foreach ($this->dueRetries($now, $afterId, self::PAGE_SIZE) as $retry) {
                $pageRows++;
                $entityId = $retry->getEntityId();
                // A row without a numeric id cannot be paged past - end the run after this page.
                $afterId = is_numeric($entityId) ? (int) $entityId : PHP_INT_MAX;

                if ($this->runTimeBudget->isPast($deadline)) {
                    $outOfTime = true;
                    break 2;
                }

                $channel = $this->channelOf($retry);
                if (($failureStreaks[$channel] ?? 0) >= self::MAX_CONSECUTIVE_CHANNEL_FAILURES) {
                    $skipped++;
                    continue;
                }

                match ($this->retryOne($retry, $now)) {
                    true => $succeeded++,
                    false => $exhausted++,
                    null => null,
                };
                $failureStreaks[$channel] = $this->lastAttemptFailed ? ($failureStreaks[$channel] ?? 0) + 1 : 0;
            }
        } while ($pageRows === self::PAGE_SIZE);

        $this->cronRunLogger->logSummary(sprintf(
            'retried %d %s, %d exhausted their retry budget',
            $succeeded,
            $this->subjectLabel(),
            $exhausted
        ) . ($skipped > 0 ? sprintf(
            '; skipped %d after %d failures in a row from the same channel, left for the next run',
            $skipped,
            self::MAX_CONSECUTIVE_CHANNEL_FAILURES
        ) : '') . ($outOfTime ? '; stopped at the time budget, the rest follow on the next run' : ''));
    }

    /**
     * @param TRetry $retry
     * @return bool|null true toward execute()'s "retried" tally, false toward its "exhausted"
     *   tally, null for everything that moves neither - the claim race was lost, the row was
     *   dropped (not a retryable failure) or postponed, or it failed but still has retries left.
     */
    private function retryOne(AbstractModel&RetryRecordInterface $retry, string $now): ?bool
    {
        $this->lastAttemptFailed = false;
        $attemptNumber = $retry->getAttempts() + 1;
        $tentativeNextRetryAt = $this->nextRetryAt($attemptNumber);

        if (!$this->retryResource->claim($retry, $now, $tentativeNextRetryAt)) {
            // Lost the race to another overlapping cron run - it already claimed this row.
            return null;
        }

        try {
            $result = null;
            switch ($this->attempt($retry)) {
                case RetryAttemptOutcome::Sent:
                    $this->retryResource->delete($retry);
                    $result = true;
                    break;
                case RetryAttemptOutcome::Dropped:
                    $this->retryResource->delete($retry);
                    break;
                case RetryAttemptOutcome::Postponed:
                    $this->retryResource->save($retry);
                    break;
                case RetryAttemptOutcome::DeadLettered:
                    $result = false;
                    break;
            }

            return $result;
        } catch (\Throwable $e) {
            $this->lastAttemptFailed = true;
            $retry->setAttempts($attemptNumber);
            $retry->setLastError($e->getMessage());
            $retry->setNextRetryAt($tentativeNextRetryAt);
            $this->retryResource->save($retry);

            $this->cronRunLogger->logFailure($this->failureLabel($retry, $attemptNumber), $e);

            return $attemptNumber >= $this->maxAttempts() ? false : null;
        }
    }
}
