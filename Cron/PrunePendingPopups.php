<?php
declare(strict_types=1);

namespace Ordo\Automation\Cron;

use Magento\Store\Model\StoreManagerInterface;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\Cron\BatchedRowDeleter;
use Ordo\Automation\Model\Cron\CronRunLogger;

/**
 * Deletes pending popups that are no longer relevant: delivered long enough ago that the popup
 * frequency cap (Model\Campaign\Action\ShowPopup reads delivered rows for it) can't need them, or
 * waited too long without ever being shown. Same enforcement role as PruneVisitorEvents, for the same
 * reason: ordo_pending_popup is meant to be a short-lived queue, not an ever-growing log.
 */
class PrunePendingPopups extends AbstractGracePeriodPruneCron
{
    private const int DELIVERED_GRACE_HOURS = 24;

    public function __construct(
        BatchedRowDeleter $batchedRowDeleter,
        CronRunLogger $cronRunLogger,
        private readonly Config $config,
        private readonly StoreManagerInterface $storeManager
    ) {
        parent::__construct($batchedRowDeleter, $cronRunLogger);
    }

    protected function tableName(): string
    {
        return 'ordo_pending_popup';
    }

    public function execute(): void
    {
        $deadline = $this->batchedRowDeleter->deadline();
        $deletedDelivered = $this->deleteWherePastGrace('delivered_at', $this->deliveredGraceHours(), $deadline);

        $deletedExpired = $this->deleteWhere(
            [
                'delivered_at IS NULL',
                'expires_at IS NOT NULL',
                'expires_at < ?' => date('Y-m-d H:i:s'),
            ],
            $deadline
        );

        // Campaign popups have no expiry date of their own: without this one queued for a customer who
        // didn't come back waited forever, and "last day of the sale" showed up a year later.
        $maxAgeDays = $this->config->getPopupMaxAgeDays();
        if ($maxAgeDays > 0) {
            $deletedExpired += $this->deleteWhere(
                [
                    'delivered_at IS NULL',
                    'created_at < ?' => date('Y-m-d H:i:s', (int) strtotime("-{$maxAgeDays} days")),
                ],
                $deadline
            );
        }

        $this->cronRunLogger->logSummary(sprintf(
            'pruned %d delivered and %d expired-undelivered pending popups',
            $deletedDelivered,
            $deletedExpired
        ));
    }

    /**
     * A popup row doesn't say which store it was shown in, so the longest cap of any store counts.
     */
    private function deliveredGraceHours(): int
    {
        $hours = self::DELIVERED_GRACE_HOURS;
        foreach ($this->storeManager->getStores() as $store) {
            $hours = max($hours, $this->config->getPopupFrequencyCapHours((int) $store->getId()));
        }

        return $hours;
    }
}
