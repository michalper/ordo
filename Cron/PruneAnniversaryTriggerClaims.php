<?php
declare(strict_types=1);

namespace Ordo\Automation\Cron;

use Ordo\Automation\Model\Cron\BatchedRowDeleter;
use Ordo\Automation\Model\Cron\CronRunLogger;

/**
 * Deletes customer_anniversary trigger claims from before last year. A claim only answers "did
 * this campaign already fire for this customer this calendar year" (Cron
 * DispatchCustomerAnniversaryCampaigns matches fired_year to the current year), so older years are
 * never read again. Last year is kept so a run right after New Year still sees it. Not a setting:
 * there is nothing to choose, any shorter keep would allow a second birthday message in a year.
 */
class PruneAnniversaryTriggerClaims
{
    private const string TABLE = 'ordo_customer_anniversary_trigger_claim';

    public function __construct(
        private readonly BatchedRowDeleter $batchedRowDeleter,
        private readonly CronRunLogger $cronRunLogger
    ) {
    }

    public function execute(): void
    {
        $keepFromYear = (int) date('Y') - 1;
        $deleted = $this->batchedRowDeleter->deleteWhere(
            self::TABLE,
            ['fired_year < ?' => $keepFromYear],
            $this->batchedRowDeleter->deadline()
        );

        $this->cronRunLogger->logSummary(sprintf(
            'pruned %d customer anniversary trigger claims from before %d',
            $deleted,
            $keepFromYear
        ));
    }
}
