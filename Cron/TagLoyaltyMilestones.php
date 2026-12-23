<?php
declare(strict_types=1);

namespace Ordo\Automation\Cron;

use Magento\Framework\FlagManager;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\Cron\CronRunLogger;
use Ordo\Automation\Model\Cron\CustomerStoreFilter;
use Ordo\Automation\Model\Cron\StoreSettingGroups;
use Ordo\Automation\Model\CustomerScoreManager;
use Ordo\Automation\Model\CustomerTagManager;
use Ordo\Automation\Model\LoyaltyTierCalculator;
use Ordo\Automation\Model\Rfm\RfmCalculator;

/**
 * Tags a customer the moment they cross a milestone — the discrete "you just unlocked
 * something" moment `Model\LoyaltyTierCalculator` (pure tier derivation) and the loyalty points
 * ledger (ADR 0044) don't have on their own, both being continuous/point-in-time rather than
 * event-like. Reuses the existing tag primitive instead of a new table: `CustomerTagManager::
 * addTag()` is already idempotent (no-ops, no duplicate "ordo_customer_tag_added" event, if the
 * customer already carries the tag) and the existing `tag_added` trigger
 * (`Observer\DispatchTagAddedCampaigns`) already fires for any newly-added tag — a campaign
 * reacts to a specific milestone with the existing `Has Tag` condition, no new trigger type
 * needed. See `docs/adr/0046-gamified-loyalty-milestones.md`.
 *
 * Milestones are never un-earned (no untagging here, unlike TagReorderCycleAtRiskCustomers'
 * at-risk tag) - a later order cancellation dropping a customer's count back below a threshold
 * doesn't strip a badge they already unlocked, matching how every real achievement/badge system
 * works.
 */
class TagLoyaltyMilestones
{
    private const string FLAG_STATE = 'ordo_loyalty_milestones_first_run';
    private const string STATE_STARTED = 'started';
    private const string STATE_DONE = 'done';

    /**
     * Fixed v1 milestone list, not admin-configurable - same "documented v1 gap, not an
     * oversight" choice ADR 0044 already made for loyalty points' redemption tiers. A store
     * wanting a different set needs a follow-up iteration (an admin-configurable list), not a
     * config field threaded through this one cron.
     *
     * @var int[]
     */
    private const array ORDER_COUNT_MILESTONES = [1, 5, 10, 25, 50];

    public function __construct(
        private readonly Config $config,
        private readonly RfmCalculator $rfmCalculator,
        private readonly CustomerScoreManager $customerScoreManager,
        private readonly LoyaltyTierCalculator $loyaltyTierCalculator,
        private readonly CustomerTagManager $customerTagManager,
        private readonly CronRunLogger $cronRunLogger,
        private readonly StoreSettingGroups $storeSettingGroups,
        private readonly CustomerStoreFilter $customerStoreFilter,
        private readonly FlagManager $flagManager
    ) {
    }

    public function execute(): void
    {
        // On or off is the only setting here, so there is at most one group.
        $groups = $this->storeSettingGroups->group(
            fn (int $storeId): ?array => $this->config->isLoyaltyMilestonesEnabled($storeId) ? [] : null
        );
        if ($groups === []) {
            return;
        }

        $storeIds = $groups[0]['storeIds'];
        $firstRun = $this->isFirstRun();
        if ($firstRun) {
            // Before the work, so a run that breaks off is finished in silence too.
            $this->flagManager->saveFlag(self::FLAG_STATE, self::STATE_STARTED);
        }

        $tagged = $this->tagOrderCountMilestones($storeIds, !$firstRun)
            + $this->tagTierMilestones($storeIds, !$firstRun);

        if ($firstRun) {
            $this->flagManager->saveFlag(self::FLAG_STATE, self::STATE_DONE);
        }

        $this->cronRunLogger->logSummary(sprintf('tagged %d new loyalty milestone(s)', $tagged));
    }

    /**
     * The first run finds milestones customers reached long ago. They get the tags, but no campaign
     * may congratulate the whole customer base at once - see docs/adr/0153. A shop that already
     * has these tags from before the flag existed had its first run then.
     */
    private function isFirstRun(): bool
    {
        $state = $this->flagManager->getFlagData(self::FLAG_STATE);
        if ($state !== null) {
            return $state === self::STATE_STARTED;
        }

        return $this->customerTagManager->searchTags('milestone_order_', 1) === []
            && $this->customerTagManager->searchTags('milestone_tier_', 1) === [];
    }

    /**
     * One pass over every customer's own order frequency (already computed in bulk by
     * RfmCalculator for the order_frequency_at_least condition), tagging every milestone
     * threshold a customer has reached, not just the highest - a customer with 12 orders has
     * earned both the 1st-order and 5th-order badges too, not only a "reached 10" one. Tagged in
     * bulk per milestone level (CustomerTagManager::addTagToCustomers()) - this can run over the
     * whole customer base.
     *
     * @param list<int>|null $storeIds
     */
    private function tagOrderCountMilestones(?array $storeIds, bool $announce): int
    {
        $aggregates = $this->rfmCalculator->getAggregatesForAllCustomers();
        $tagged = 0;

        foreach (self::ORDER_COUNT_MILESTONES as $milestone) {
            $qualifyingIds = [];
            foreach ($aggregates as $customerId => $aggregate) {
                if ($aggregate['frequency'] >= $milestone) {
                    $qualifyingIds[] = $customerId;
                }
            }

            if ($qualifyingIds === []) {
                continue;
            }

            $tagged += $this->customerTagManager->addTagToCustomers(
                $this->customerStoreFilter->keep($qualifyingIds, $storeIds),
                $this->orderCountTag($milestone),
                $announce
            );
        }

        return $tagged;
    }

    /**
     * Silver and Gold each get their own tag - a customer who has reached Gold has, by
     * definition, already crossed the (lower) Silver threshold too, so both fire for them, not
     * just Gold. Bronze is the implicit floor every customer starts at, not an achievement, so
     * it gets no milestone tag at all.
     *
     * @param list<int>|null $storeIds
     */
    private function tagTierMilestones(?array $storeIds, bool $announce): int
    {
        $tagged = 0;

        foreach ([LoyaltyTierCalculator::SILVER, LoyaltyTierCalculator::GOLD] as $tier) {
            $threshold = $this->loyaltyTierCalculator->getMinimumScoreForTier($tier);
            if ($threshold === null) {
                continue;
            }

            $tagged += $this->customerTagManager->addTagToCustomers(
                $this->customerStoreFilter->keep(
                    $this->customerScoreManager->getCustomerIdsWithScoreAtLeast($threshold),
                    $storeIds
                ),
                $this->tierTag($tier),
                $announce
            );
        }

        return $tagged;
    }

    public function orderCountTag(int $milestone): string
    {
        return 'milestone_order_' . $milestone;
    }

    public function tierTag(string $tier): string
    {
        return 'milestone_tier_' . $tier;
    }
}
