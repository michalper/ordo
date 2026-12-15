<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration\Fixture;

use Ordo\Automation\Cron\DispatchCustomerAnniversaryCampaigns;

/**
 * The real anniversary cron, run as of a fixed date - "today" otherwise can't be Feb 28 of a
 * non-leap year whenever a test happens to run.
 */
class FixedDateCustomerAnniversaryCampaigns extends DispatchCustomerAnniversaryCampaigns
{
    public static string $today = 'now';

    protected function today(): \DateTimeImmutable
    {
        return new \DateTimeImmutable(self::$today);
    }
}
