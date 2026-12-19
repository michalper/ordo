<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Queue;

use Magento\Framework\MessageQueue\PublisherInterface;
use Ordo\Automation\Model\BackgroundJob\BackgroundJobState;

/**
 * Queues an admin's "run this store-wide job now" request instead of running it inside the HTTP
 * request - such a job can take minutes on a big store. Only the request that flips the job
 * idle -> queued (BackgroundJobState::requestRun()) publishes, so repeated clicks, a second admin
 * or a job that just finished never add another message. The message is just the job code;
 * BackgroundJobConsumer runs it.
 */
class BackgroundJobPublisher
{
    public const string TOPIC = 'ordo.automation.background_job';

    public function __construct(
        private readonly PublisherInterface $publisher,
        private readonly BackgroundJobState $jobState
    ) {
    }

    /**
     * @return bool true if the job was queued, false if skipped (already queued/running or
     *   finished within the cooldown)
     */
    public function request(string $jobCode): bool
    {
        if (!$this->jobState->requestRun($jobCode)) {
            return false;
        }

        try {
            $this->publisher->publish(self::TOPIC, $jobCode);
        } catch (\Throwable $e) {
            // Nothing will ever consume a message that was never published - don't leave the
            // job locked as queued until the stale timeout.
            $this->jobState->release($jobCode);
            throw $e;
        }

        return true;
    }
}
