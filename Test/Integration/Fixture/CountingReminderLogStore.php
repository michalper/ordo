<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration\Fixture;

use Ordo\Automation\Model\Cron\ReminderLogStore;

/**
 * The real claim store against the real database, recording the match conditions of every
 * claim() call - so a test can prove which customers reached the per-customer claim lock.
 */
class CountingReminderLogStore extends ReminderLogStore
{
    /** @var array<int, array<string, int|string>> */
    public array $claimCalls = [];

    public function claim(string $table, array $matchConditions, array $insertData): bool
    {
        $this->claimCalls[] = $matchConditions;

        return parent::claim($table, $matchConditions, $insertData);
    }
}
