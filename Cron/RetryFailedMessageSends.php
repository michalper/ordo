<?php
declare(strict_types=1);

namespace Ordo\Automation\Cron;

use Magento\Framework\Model\AbstractModel;
use Ordo\Automation\Api\Campaign\ActionInterface;
use Ordo\Automation\Model\Campaign\ActionPool;
use Ordo\Automation\Model\Campaign\MessageSendRetryQueue;
use Ordo\Automation\Model\Cron\CronRunLogger;
use Ordo\Automation\Model\Cron\RunTimeBudget;
use Ordo\Automation\Model\MessageSendRetry;
use Ordo\Automation\Model\ResourceModel\MessageSendRetry as MessageSendRetryResource;
use Ordo\Automation\Model\ResourceModel\MessageSendRetry\CollectionFactory as MessageSendRetryCollectionFactory;
use Ordo\Automation\Model\RetryRecordInterface;

/**
 * Re-attempts every ordo_message_send_retry row due for another try (see
 * etc/db_schema.xml's own comment and Model\Campaign\MessageSendRetryQueue, which creates these
 * rows in the first place from Send{Email,Sms,WhatsApp}'s own exhausted-SendRetrier failures).
 * The claim/attempt/reschedule/dead-letter loop itself lives in AbstractRetryFailedCron.
 *
 * Retrying means simply re-running the whole action (ActionPool::get($actionType)->execute())
 * against the same stored context+params — the same "just resume it" idea
 * Cron\RetryFailedCampaignActions already uses for scheduled-action resumes. That re-runs the
 * action's own consent/quiet-hours/frequency-cap checks too, which is correct: a customer who
 * opted out between the original attempt and this retry must not get sent to anyway. A retry that
 * falls into quiet hours (or away from the optimal send hour) waits in this same row.
 *
 * @extends AbstractRetryFailedCron<MessageSendRetry>
 */
class RetryFailedMessageSends extends AbstractRetryFailedCron
{
    public const int MAX_ATTEMPTS = 5;

    public function __construct(
        private readonly MessageSendRetryCollectionFactory $messageSendRetryCollectionFactory,
        MessageSendRetryResource $messageSendRetryResource,
        private readonly ActionPool $actionPool,
        private readonly MessageSendRetryQueue $messageSendRetryQueue,
        CronRunLogger $cronRunLogger,
        RunTimeBudget $runTimeBudget
    ) {
        parent::__construct($messageSendRetryResource, $cronRunLogger, $runTimeBudget);
    }

    protected function dueRetries(string $now, int $afterId, int $pageSize): iterable
    {
        $due = $this->messageSendRetryCollectionFactory->create();
        $due->addDueFilter($now, self::MAX_ATTEMPTS, $afterId, $pageSize);

        /** @var iterable<MessageSendRetry> $due */
        return $due;
    }

    protected function nextRetryAt(int $attemptNumber): string
    {
        return $this->messageSendRetryQueue->nextRetryAt($attemptNumber);
    }

    /**
     * @param MessageSendRetry $retry
     */
    protected function attempt(AbstractModel&RetryRecordInterface $retry): RetryAttemptOutcome
    {
        $action = $this->actionPool->get($retry->getActionType());
        if (!$action instanceof ActionInterface) {
            // Action type no longer registered (module config changed since this row was
            // enqueued) - nothing sane to retry, leave it as a dead letter immediately.
            return RetryAttemptOutcome::DeadLettered;
        }

        $context = $retry->getContext();
        $context[MessageSendRetryQueue::RETRY_CONTEXT_FLAG] = true;
        $action->execute($context, $retry->getParams());

        $postponedUntil = $context[MessageSendRetryQueue::RETRY_POSTPONED_UNTIL] ?? null;
        if (is_string($postponedUntil)) {
            unset(
                $context[MessageSendRetryQueue::RETRY_POSTPONED_UNTIL],
                $context[MessageSendRetryQueue::RETRY_CONTEXT_FLAG]
            );
            // Saved too: it records that the wait for the optimal send hour already happened.
            $retry->setContext($context);
            $retry->setNextRetryAt($postponedUntil);

            return RetryAttemptOutcome::Postponed;
        }

        return RetryAttemptOutcome::Sent;
    }

    /**
     * @param MessageSendRetry $retry
     */
    /**
     * send_email, send_sms and send_whatsapp go to different providers - an SMS outage must not
     * stop email retries.
     *
     * @param MessageSendRetry $retry
     */
    protected function channelOf(AbstractModel&RetryRecordInterface $retry): string
    {
        return $retry->getActionType();
    }

    protected function failureLabel(AbstractModel&RetryRecordInterface $retry, int $attemptNumber): string
    {
        return sprintf('retry message send "%s" (attempt %d)', $retry->getActionType(), $attemptNumber);
    }

    protected function maxAttempts(): int
    {
        return self::MAX_ATTEMPTS;
    }

    protected function subjectLabel(): string
    {
        return 'message send(s)';
    }
}
