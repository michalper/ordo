<?php
declare(strict_types=1);

namespace Ordo\Automation\Cron;

use Ordo\Automation\Model\Campaign\CampaignStatsCounter;
use Ordo\Automation\Model\Cron\CronRunLogger;
use Ordo\Automation\Model\Cron\RunTimeBudget;

/**
 * Keeps ordo_campaign_stats current for the campaign comparison report (docs/adr/0130): recounts
 * campaigns one at a time, the ones recounted longest ago first, for at most self::RUN_SECONDS.
 * A run that runs out of time leaves the rest for the next one, which starts with exactly those.
 */
class RefreshCampaignStats
{
    private const int RUN_SECONDS = 240;

    public function __construct(
        private readonly CampaignStatsCounter $campaignStatsCounter,
        private readonly RunTimeBudget $runTimeBudget,
        private readonly CronRunLogger $cronRunLogger
    ) {
    }

    public function execute(): void
    {
        $deadline = $this->runTimeBudget->deadline(self::RUN_SECONDS);
        $campaignIds = $this->campaignStatsCounter->campaignIdsByOldestRefresh();

        $recounted = 0;
        foreach ($campaignIds as $campaignId) {
            if ($this->runTimeBudget->isPast($deadline)) {
                break;
            }
            $this->campaignStatsCounter->recount($campaignId);
            $recounted++;
        }

        $this->cronRunLogger->logSummary(sprintf(
            'recounted %d of %d campaign(s)',
            $recounted,
            count($campaignIds)
        ));
    }
}
