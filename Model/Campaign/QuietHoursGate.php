<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Campaign;

use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\CampaignDispatcher;
use Ordo\Automation\Model\CustomerStoreResolver;
use Psr\Log\LoggerInterface;

/**
 * Mirrors FrequencyCapGate's "check, and if blocked, don't proceed" shape, called identically
 * from each Send* campaign action - but where FrequencyCapGate's blocked branch permanently
 * suppresses a send, this one DEFERS it: it writes a scheduled-action row (via
 * CampaignDispatcher::deferActionUntil(), reusing the exact same ordo_campaign_scheduled_action
 * mechanism delay_minutes actions already use) pointing back at the same action, timed for the
 * next moment quiet hours end in the customer's own timezone. Cron\RunScheduledCampaignActions
 * then resumes and re-runs the send normally - this gate is checked again at that point too, so
 * a customer whose quiet-hours window somehow still applies (clock skew, config changed
 * mid-flight) is deferred again rather than force-sent.
 */
class QuietHoursGate
{
    public function __construct(
        private readonly Config $config,
        private readonly CustomerTimezoneResolver $customerTimezoneResolver,
        private readonly QuietHoursCalculator $quietHoursCalculator,
        private readonly CampaignDispatcher $campaignDispatcher,
        private readonly DateTime $dateTime,
        private readonly LoggerInterface $logger,
        private readonly CustomerRepositoryInterface $customerRepository,
        private readonly CustomerStoreResolver $customerStoreResolver
    ) {
    }

    /**
     * $context is by reference (not by value) so a deferral can mark it - see
     * CampaignDispatcher::deferActionUntil()'s own DEFERRED_CONTEXT_FLAG docblock for why: without
     * it, the dispatcher's own action-chain loop has no way to tell a defer apart from this action
     * having actually run, and would wrongly continue to the next action in the chain instead of
     * pausing it the same way a delay_minutes action does.
     *
     * @param array<string, mixed> $context
     * @return bool true if the send may proceed, false if it was deferred (already scheduled to
     *     resume later - the caller just needs to stop, not log/schedule anything itself)
     */
    public function allows(int $customerId, int $campaignId, int $actionId, array &$context, ?int $storeId = null): bool
    {
        // No caller passes a store - and they run in the queue consumer/cron, where the ambient
        // scope is the default store - so quiet hours set (or switched off) for the customer's
        // own store view were ignored. Fall back to the customer's own store.
        $storeId ??= $this->customerStoreId($customerId);

        if (!$this->config->isQuietHoursEnabled($storeId)) {
            return true;
        }

        if ($actionId <= 0) {
            // A synthetic (never-persisted) action - e.g. a split-variant's own action, which has
            // no real ordo_campaign_action row - can't be safely deferred: deferActionUntil()'s
            // resume_action_id is a hard FK to that table. Same known limitation delay_minutes
            // already has inside split variants (see CampaignDispatcher::runSplit()'s docblock);
            // proceed with the send rather than silently dropping it.
            return true;
        }

        $timezone = $this->customerTimezoneResolver->resolve($customerId, $storeId);
        $startHour = $this->config->getQuietHoursStartHour($storeId);
        $endHour = $this->config->getQuietHoursEndHour($storeId);
        $nowUtc = new \DateTimeImmutable('@' . $this->dateTime->gmtTimestamp());

        if (!$this->quietHoursCalculator->isWithinQuietHours($timezone, $startHour, $endHour, $nowUtc)) {
            return true;
        }

        $runAtUtc = $this->quietHoursCalculator->nextQuietHoursEndUtc($timezone, $endHour, $nowUtc);

        $this->logger->info(sprintf(
            'Ordo_Automation: campaign #%d action #%d deferred for customer #%d until %s (quiet hours).',
            $campaignId,
            $actionId,
            $customerId,
            $runAtUtc->format('Y-m-d H:i:s')
        ));

        $this->campaignDispatcher->deferActionUntil($campaignId, $actionId, $runAtUtc->format('Y-m-d H:i:s'), $context);

        return false;
    }

    /**
     * Null (default scope, as before) when the customer can't be loaded.
     */
    private function customerStoreId(int $customerId): ?int
    {
        try {
            return $this->customerStoreResolver->resolveStoreId($this->customerRepository->getById($customerId));
        } catch (\Throwable) {
            return null;
        }
    }
}
