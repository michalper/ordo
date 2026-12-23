<?php
declare(strict_types=1);

namespace Ordo\Automation\Cron;

use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Ordo\Automation\Api\Data\CampaignTriggerInterface;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\CampaignDispatcher;
use Ordo\Automation\Model\CampaignTrigger;
use Ordo\Automation\Model\Cron\CronRunLogger;
use Ordo\Automation\Model\Cron\ReminderLogStore;
use Ordo\Automation\Model\Cron\RunTimeBudget;
use Ordo\Automation\Model\ResourceModel\Campaign\Trigger\CollectionFactory as CampaignTriggerCollectionFactory;
use Ordo\Automation\Model\Segment\SegmentAudienceSizeRecalculator;
use Ordo\Automation\Model\Segment\SegmentMemberStore;

/**
 * Finds every enabled campaign's own `segment_blast` trigger and, for each one, dispatches it
 * (via CampaignDispatcher::dispatchScheduledTrigger() - a specific campaign_id, not the generic
 * dispatch() that fans out to every campaign listening for an event name) for every customer
 * SegmentMemberResolver currently resolves for that trigger's own `segment_id` param.
 *
 * Closes the ROADMAP.md gap no other trigger fills: every existing trigger either reacts to a
 * real event, or - like TRIGGER_SCHEDULED_AT/TRIGGER_RECURRING_SCHEDULE - fires campaign-wide
 * with no customer_id in context at all. This is the "send this campaign to a segment, now or at
 * a scheduled time" primitive, built the same cron-scan shape every other trigger here uses
 * (CLAUDE.md's "everything is a cron-driven scan against claim tables" convention).
 *
 * ordo_segment_blast_trigger_claim is a one-dispatch-per-(customer_id, campaign_id)-pair-forever
 * claim (same shape as ordo_review_request_log, not customer_inactive's re-firable cooldown
 * window - a blast has no notion of leaving and re-entering to re-fire from).
 *
 * Members come from the segment's stored membership (Model\Segment\SegmentMemberStore), which
 * is re-resolved at most once per MEMBERSHIP_MAX_AGE_SECONDS: a scan finding it older (or never
 * computed, e.g. the segment was just edited) recounts the segment first, so a new blast still
 * goes out on the first scan. Before, every 5-minute scan re-resolved the whole segment forever.
 * A customer who joins the segment after the blast started still gets it exactly once, after the
 * next re-resolve - up to an hour later (see CampaignTriggerInterface::TRIGGER_SEGMENT_BLAST and
 * docs/adr/0117).
 */
class DispatchSegmentBlastCampaigns extends AbstractTriggerRowClaimedDispatchCron
{
    private const string CLAIM_TABLE = 'ordo_segment_blast_trigger_claim';

    public const int MEMBERSHIP_MAX_AGE_SECONDS = 3600;

    public function __construct(
        private readonly Config $config,
        CampaignTriggerCollectionFactory $campaignTriggerCollectionFactory,
        private readonly SegmentAudienceSizeRecalculator $recalculator,
        private readonly SegmentMemberStore $memberStore,
        CampaignDispatcher $campaignDispatcher,
        ReminderLogStore $reminderLogStore,
        CronRunLogger $cronRunLogger,
        private readonly TimezoneInterface $timezone,
        RunTimeBudget $runTimeBudget
    ) {
        parent::__construct(
            $campaignTriggerCollectionFactory,
            $campaignDispatcher,
            $reminderLogStore,
            $cronRunLogger,
            $runTimeBudget
        );
    }

    protected function isEnabled(): bool
    {
        return $this->config->isSegmentBlastTriggerEnabled();
    }

    protected function triggerEventCode(): string
    {
        return CampaignTriggerInterface::TRIGGER_SEGMENT_BLAST;
    }

    protected function claimTable(): string
    {
        return self::CLAIM_TABLE;
    }

    protected function candidateCustomerIds(CampaignTrigger $trigger): ?array
    {
        $params = $trigger->getParams();
        $segmentId = $params['segment_id'] ?? null;
        if ($segmentId === null || !is_numeric($segmentId)) {
            return null;
        }

        $rawScheduledAt = $params['scheduled_at'] ?? '';
        $scheduledAt = trim(is_string($rawScheduledAt) ? $rawScheduledAt : '');
        if ($scheduledAt !== '' && !$this->hasStarted($scheduledAt)) {
            // Not due yet - the admin scheduled a future start, same gate TRIGGER_SCHEDULED_AT's
            // own ScheduledTriggerScanner applies.
            return null;
        }

        if (!$this->recalculator->refreshMembershipIfOlderThan((int) $segmentId, self::MEMBERSHIP_MAX_AGE_SECONDS)) {
            // Stale, but a recount of this segment is already queued/running - the next scan
            // reads its result instead of sending from outdated members.
            return null;
        }

        return $this->memberStore->fetchCustomerIds((int) $segmentId);
    }

    protected function claimMatchConditions(CampaignTrigger $trigger): array
    {
        // No date window here, unlike customer_inactive's cooldown claim - once claimed, this
        // (customer, campaign) pair never fires again.
        //
        // Keys must be 'column = ?', not a bare column name - a bare name makes
        // Zend_Db_Select::where()'s quoteInto() a no-op, degrading the claim check to a
        // truthy-column test that falsely reports every other (customer, campaign) pair as
        // already claimed once any row exists in this table (a real bug this class once had).
        return ['campaign_id = ?' => $trigger->getCampaignId()];
    }

    protected function claimInsertRow(CampaignTrigger $trigger, int $customerId): array
    {
        return ['customer_id' => $customerId, 'campaign_id' => $trigger->getCampaignId()];
    }

    /**
     * The admin types the start time in the store's timezone (the field's own label says so).
     * A date nobody can read never starts the blast: sending to a whole segment at the wrong moment
     * can't be taken back.
     */
    private function hasStarted(string $scheduledAt): bool
    {
        try {
            $startAt = new \DateTimeImmutable($scheduledAt, new \DateTimeZone($this->timezone->getConfigTimezone()));
        } catch (\Exception) {
            return false;
        }

        return $startAt->getTimestamp() <= time();
    }
}
