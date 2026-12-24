<?php
declare(strict_types=1);

namespace Ordo\Automation\Cron;

use Ordo\Automation\Model\CampaignDispatcher;
use Ordo\Automation\Model\CampaignTrigger;
use Ordo\Automation\Model\Cron\CronRunLogger;
use Ordo\Automation\Model\Cron\ReminderLogStore;
use Ordo\Automation\Model\Cron\RunTimeBudget;
use Ordo\Automation\Model\ResourceModel\Campaign\Trigger\CollectionFactory as CampaignTriggerCollectionFactory;

/**
 * Shared by the single-campaign (dispatchScheduledTrigger(), not the fan-out-to-every-campaign
 * dispatch()) trigger-scan crons: DispatchCustomerAnniversaryCampaigns,
 * DispatchCustomerInactiveCampaigns, DispatchSegmentBlastCampaigns. The sibling shape for
 * dispatch()-fan-out triggers already has its own base, AbstractCappedTriggerDispatchCron - this
 * is the equivalent for triggers scoped to one specific campaign_id.
 *
 * Each subclass only answers: is this trigger type enabled, which customers currently qualify
 * for a given trigger row (or null to skip that trigger entirely - its own params didn't
 * validate), and what does the claim row for one (trigger, customer) pair look like - the claim-
 * before-dispatch-with-rollback-on-failure shell itself is identical everywhere.
 *
 * A claim always matches on customer_id plus whatever claimMatchConditions() returns for the
 * trigger (never per customer), so customers who already hold a matching claim are found in one
 * batched query per chunk and skipped before the per-customer claim() lock - otherwise a segment
 * blast that stays enabled re-claims (lock + count + unlock) every member on every 5-minute scan.
 *
 * One run dispatches at most MAX_DISPATCHES_PER_RUN customers and stops once it has run for
 * TIME_BUDGET_SECONDS (each dispatch runs the campaign's actions inline, so a slow email/SMS
 * provider makes every dispatch slow). Customers not reached are unclaimed, so the next run picks
 * them up - which is why the daily triggers run hourly through the day in etc/crontab.xml.
 */
abstract class AbstractTriggerRowClaimedDispatchCron
{
    private const int PREFILTER_CHUNK_SIZE = 1000;

    public const int MAX_DISPATCHES_PER_RUN = 1000;

    public const int TIME_BUDGET_SECONDS = 240;

    private int $deadline = 0;

    private int $dispatchesLeft = 0;

    private bool $stoppedAtRunLimit = false;

    private int $dispatchedInRun = 0;

    public function __construct(
        private readonly CampaignTriggerCollectionFactory $campaignTriggerCollectionFactory,
        private readonly CampaignDispatcher $campaignDispatcher,
        private readonly ReminderLogStore $reminderLogStore,
        private readonly CronRunLogger $cronRunLogger,
        private readonly RunTimeBudget $runTimeBudget
    ) {
    }

    abstract protected function isEnabled(): bool;

    abstract protected function triggerEventCode(): string;

    abstract protected function claimTable(): string;

    /**
     * @return int[]|null null (or an empty array) skips this trigger entirely.
     */
    abstract protected function candidateCustomerIds(CampaignTrigger $trigger): ?array;

    /**
     * What "already claimed" means for this trigger, besides the customer itself (e.g. same
     * campaign, within a cooldown window, in the same year). Must not filter on customer_id - the
     * same conditions back both the batched pre-filter and each per-customer claim() re-check.
     *
     * @return array<string, int|string> Zend_Db_Select::where() condition => bind value
     */
    abstract protected function claimMatchConditions(CampaignTrigger $trigger): array;

    /**
     * @return array<string, mixed> the claim row to insert for this (trigger, customer) pair
     */
    abstract protected function claimInsertRow(CampaignTrigger $trigger, int $customerId): array;

    public function execute(): void
    {
        if (!$this->isEnabled()) {
            return;
        }

        $this->startRunLimits();

        $dispatched = 0;
        foreach ($this->enabledTriggers() as $trigger) {
            if ($this->stoppedAtRunLimit) {
                break;
            }

            try {
                $dispatched += $this->dispatchForTrigger($trigger);
            } catch (\Throwable $e) {
                $this->logScanFailure($trigger, $e);
            }
        }
        $this->dispatchedInRun = $dispatched;

        $this->cronRunLogger->logSummary(
            sprintf('dispatched %d %s trigger(s)', $dispatched, $this->triggerEventCode())
            . ($this->stoppedAtRunLimit ? '; stopped at the per-run limit, the rest follow on the next run' : '')
        );
    }

    /**
     * Whether execute() would find anybody to dispatch to right now.
     */
    public function hasCustomersLeft(): bool
    {
        if (!$this->isEnabled()) {
            return false;
        }

        foreach ($this->enabledTriggers() as $trigger) {
            try {
                foreach ($this->unclaimedCustomerIds($trigger) as $ignored) {
                    return true;
                }
            } catch (\Throwable $e) {
                $this->logScanFailure($trigger, $e);
            }
        }

        return false;
    }

    /**
     * Whether the last execute() stopped at its limits with customers left. False when it reached
     * nobody at all: something is wrong then, and trying again at once would only repeat it.
     */
    public function shouldContinueNow(): bool
    {
        return $this->stoppedAtRunLimit && $this->dispatchedInRun > 0;
    }

    /**
     * @return iterable<CampaignTrigger>
     */
    private function enabledTriggers(): iterable
    {
        $triggers = $this->campaignTriggerCollectionFactory->create();
        $triggers->addTriggerEventsFilter([$this->triggerEventCode()]);
        $triggers->addEnabledCampaignFilter();

        /** @var iterable<CampaignTrigger> $triggers */
        return $triggers;
    }

    private function logScanFailure(CampaignTrigger $trigger, \Throwable $e): void
    {
        $this->cronRunLogger->logFailure(
            sprintf('scan %s trigger #%d', $this->triggerEventCode(), (int) $trigger->getEntityId()),
            $e
        );
    }

    private function startRunLimits(): void
    {
        $this->dispatchedInRun = 0;
        $this->deadline = $this->runTimeBudget->deadline(self::TIME_BUDGET_SECONDS);
        $this->dispatchesLeft = self::MAX_DISPATCHES_PER_RUN;
        $this->stoppedAtRunLimit = false;
    }

    /**
     * Checked before each claim, so a run stops (and says so) only when a customer is actually
     * left over.
     */
    private function reachedRunLimit(): bool
    {
        $this->stoppedAtRunLimit = $this->dispatchesLeft <= 0 || $this->runTimeBudget->isPast($this->deadline);

        return $this->stoppedAtRunLimit;
    }

    private function dispatchForTrigger(CampaignTrigger $trigger): int
    {
        $matchConditions = $this->claimMatchConditions($trigger);

        $dispatched = 0;
        foreach ($this->unclaimedCustomerIds($trigger) as $customerId) {
            // Somebody claimed for a campaign switched off a moment ago would never get it, not even
            // after it is switched on again.
            if ($this->reachedRunLimit() || $this->campaignDispatcher->isSwitchedOff($trigger->getCampaignId())) {
                return $dispatched;
            }

            $claimed = $this->claimAndDispatch($trigger, $customerId, $matchConditions);
            $dispatched += $claimed;
            $this->dispatchesLeft -= $claimed;
        }

        return $dispatched;
    }

    /**
     * @return iterable<int>
     */
    private function unclaimedCustomerIds(CampaignTrigger $trigger): iterable
    {
        $matchConditions = $this->claimMatchConditions($trigger);
        foreach (array_chunk($this->candidateCustomerIds($trigger) ?? [], self::PREFILTER_CHUNK_SIZE) as $chunk) {
            $alreadyClaimed = $this->reminderLogStore->fetchExistingIds(
                $this->claimTable(),
                'customer_id',
                $chunk,
                $matchConditions
            );

            foreach ($chunk as $customerId) {
                if (!isset($alreadyClaimed[$customerId])) {
                    yield $customerId;
                }
            }
        }
    }

    /**
     * @param array<string, mixed> $context
     */
    protected function runCampaign(int $campaignId, array $context): void
    {
        $this->campaignDispatcher->dispatchScheduledTrigger($campaignId, $context);
    }

    /**
     * @param array<string, int|string> $matchConditions
     * @return int 1 if this call claimed and dispatched the trigger for the customer, else 0
     */
    private function claimAndDispatch(CampaignTrigger $trigger, int $customerId, array $matchConditions): int
    {
        $campaignId = $trigger->getCampaignId();
        $claimTable = $this->claimTable();
        $triggerEvent = $this->triggerEventCode();
        $claimRow = $this->claimInsertRow($trigger, $customerId);

        // Claim BEFORE dispatching, not after - a crash between a successful dispatch and the
        // claim write must never cause a duplicate dispatch on the next tick. claim() re-checks
        // this trigger's own claim condition atomically under its own lock - the batched
        // pre-filter above only skips the obvious repeats, it is not the guard.
        if (!$this->reminderLogStore->claim(
            $claimTable,
            ['customer_id = ?' => $customerId] + $matchConditions,
            $claimRow
        )) {
            return 0;
        }

        try {
            $this->runCampaign($campaignId, [
                'customer_id' => $customerId,
                'trigger_event' => $triggerEvent,
            ]);
        } catch (\Throwable $e) {
            $this->reminderLogStore->deleteMatching($claimTable, $claimRow);
            $this->cronRunLogger->logFailure(
                sprintf(
                    'dispatch %s trigger for campaign #%d, customer #%d',
                    $triggerEvent,
                    $campaignId,
                    $customerId
                ),
                $e
            );

            return 0;
        }

        return 1;
    }
}
