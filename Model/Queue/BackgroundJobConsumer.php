<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Queue;

use Ordo\Automation\Model\BackgroundJob\BackgroundJobInterface;
use Ordo\Automation\Model\BackgroundJob\BackgroundJobState;
use Psr\Log\LoggerInterface;

/**
 * Consumer side of BackgroundJobPublisher: claims the job (so a duplicate or redelivered message
 * never runs it twice at once), runs it and stores its result. Runs as a single, sequential
 * consumer process (see etc/queue_consumer.xml), so heavy admin-requested jobs are worked off one
 * at a time instead of hitting the database in parallel.
 */
class BackgroundJobConsumer
{
    /**
     * @param array<string, BackgroundJobInterface> $jobs job code => job, from di.xml
     */
    public function __construct(
        private readonly BackgroundJobState $jobState,
        private readonly LoggerInterface $logger,
        private readonly array $jobs = []
    ) {
    }

    public function execute(string $message): void
    {
        $job = $this->jobs[$message] ?? null;
        if (!$job instanceof BackgroundJobInterface) {
            $this->logger->error(
                sprintf('Ordo_Automation: dropped a background job message for unknown job "%s"', $message)
            );
            return;
        }

        if (!$this->jobState->claimQueued($message)) {
            // Already running elsewhere, or a duplicate message for a run that already finished.
            return;
        }

        try {
            $result = $job->run();
        } catch (\Throwable $e) {
            $this->logger->error(
                sprintf('Ordo_Automation: background job "%s" failed: %s', $message, $e->getMessage())
            );
            $result = sprintf('Failed: %s', $e->getMessage());
        }

        $this->jobState->finish($message, $result);
    }
}
