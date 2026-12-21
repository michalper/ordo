<?php
declare(strict_types=1);

namespace Ordo\Automation\Cron;

use Magento\Framework\FlagManager;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Ordo\Automation\Model\Cron\CronRunLogger;
use Ordo\Automation\Model\Cron\RunTimeBudget;
use Ordo\Automation\Model\Recommendation\CoPurchaseIndex;

/**
 * Rebuilds the "bought together" index (Model\Recommendation\CoPurchaseIndex) one SKU at a time,
 * in SKU order, for at most self::RUN_SECONDS per run. Where it stopped is kept in a flag, so the
 * next run carries on from there; once it reaches the last SKU the cycle is finished, rows no
 * longer reached are removed and the next run starts over from the first SKU. About 50 ms a SKU,
 * so a 20k-SKU store is fully rebuilt every few hours.
 */
class RefreshCoPurchaseIndex
{
    public const string FLAG_CODE = 'ordo_automation_co_purchase_progress';

    private const int RUN_SECONDS = 240;

    public function __construct(
        private readonly CoPurchaseIndex $coPurchaseIndex,
        private readonly FlagManager $flagManager,
        private readonly RunTimeBudget $runTimeBudget,
        private readonly DateTime $dateTime,
        private readonly CronRunLogger $cronRunLogger
    ) {
    }

    public function execute(): void
    {
        $deadline = $this->runTimeBudget->deadline(self::RUN_SECONDS);
        $progress = $this->flagManager->getFlagData(self::FLAG_CODE);
        $cursor = is_array($progress) && is_string($progress['cursor'] ?? null) ? $progress['cursor'] : '';
        $cycleStartedAt = is_array($progress) && is_string($progress['cycle_started_at'] ?? null)
            ? $progress['cycle_started_at']
            : $this->dateTime->gmtDate();

        $refreshed = 0;
        $finished = false;
        try {
            $outOfTime = false;
            foreach ($this->coPurchaseIndex->skusAfter($cursor) as $sku) {
                if ($this->runTimeBudget->isPast($deadline)) {
                    $outOfTime = true;
                    break;
                }
                $this->coPurchaseIndex->refreshSku($sku);
                $cursor = $sku;
                $refreshed++;
            }
            $finished = !$outOfTime;
        } finally {
            // Also on an exception: the SKUs already rebuilt are not redone next run.
            if (!$finished) {
                $this->flagManager->saveFlag(
                    self::FLAG_CODE,
                    ['cursor' => $cursor, 'cycle_started_at' => $cycleStartedAt]
                );
            }
        }

        if (!$finished) {
            $this->cronRunLogger->logSummary(sprintf('refreshed %d product(s), continuing next run', $refreshed));

            return;
        }

        $this->flagManager->deleteFlag(self::FLAG_CODE);
        $removed = $this->coPurchaseIndex->deleteRefreshedBefore($cycleStartedAt);
        $this->cronRunLogger->logSummary(sprintf(
            'refreshed %d product(s), rebuild cycle finished, removed %d outdated row(s)',
            $refreshed,
            $removed
        ));
    }
}
