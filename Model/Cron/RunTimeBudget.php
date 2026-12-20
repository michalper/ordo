<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Cron;

use Magento\Framework\Stdlib\DateTime\DateTime;

/**
 * Wall-clock budget for one cron run (AGENTS.md "Performance rules": every run has a cap and
 * finishes well inside its schedule interval). A cron takes a deadline when it starts and checks
 * it between rows; whatever is left stays unclaimed for the next run. Stateless, so one shared
 * instance serves every cron in the process.
 */
class RunTimeBudget
{
    public function __construct(
        private readonly DateTime $dateTime
    ) {
    }

    /**
     * @return int Unix time by which a run starting now must stop.
     */
    public function deadline(int $seconds): int
    {
        return $this->dateTime->gmtTimestamp() + $seconds;
    }

    public function isPast(int $deadline): bool
    {
        return $this->dateTime->gmtTimestamp() >= $deadline;
    }
}
