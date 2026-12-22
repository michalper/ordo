<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Message;

use Magento\Framework\Notification\MessageInterface;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\Health\CronQueueHealth;

/**
 * The admin's system message (the bar at the top of every admin page) for a stopped cron or
 * stuck queue - without either, Ordo silently sends nothing, and nobody notices until a customer
 * or a report does.
 */
class CronQueueHealthMessage implements MessageInterface
{
    private ?bool $cronStalled = null;
    private ?int $stuckMessages = null;

    public function __construct(
        private readonly Config $config,
        private readonly CronQueueHealth $health
    ) {
    }

    public function getIdentity(): string
    {
        return 'ordo_automation_cron_queue_health';
    }

    public function isDisplayed(): bool
    {
        if (!$this->config->isHealthAdminWarningEnabled()) {
            return false;
        }

        return $this->isCronStalled() || $this->stuckMessages() > 0;
    }

    public function getText(): string
    {
        $problems = [];
        if ($this->isCronStalled()) {
            $problems[] = (string) __(
                'none of its scheduled jobs has run in the last %1 minutes.'
                    . ' Check that the Magento cron job is running.',
                CronQueueHealth::CRON_STALE_AFTER_MINUTES
            );
        }
        $stuck = $this->stuckMessages();
        if ($stuck > 0) {
            $problems[] = (string) __(
                '%1 queued campaign tasks have waited more than %2 minutes.'
                    . ' Check that the queue consumers are running.',
                $stuck,
                CronQueueHealth::QUEUE_STUCK_AFTER_MINUTES
            );
        }

        return (string) __('Ordo Automation is not sending reminders or campaigns: %1', implode(' ', $problems));
    }

    public function getSeverity(): int
    {
        return self::SEVERITY_MAJOR;
    }

    private function isCronStalled(): bool
    {
        return $this->cronStalled ??= $this->health->isCronStalled();
    }

    private function stuckMessages(): int
    {
        return $this->stuckMessages ??= $this->health->countStuckQueueMessages();
    }
}
