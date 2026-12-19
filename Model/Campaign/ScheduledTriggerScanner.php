<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Campaign;

use Magento\Cron\Model\ScheduleFactory as CronScheduleFactory;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Ordo\Automation\Api\Data\CampaignTriggerInterface;
use Ordo\Automation\Model\CampaignDispatcher;
use Ordo\Automation\Model\CampaignTrigger;
use Ordo\Automation\Model\ResourceModel\Campaign\ScheduledTriggerState;
use Ordo\Automation\Model\ResourceModel\Campaign\Trigger\CollectionFactory as CampaignTriggerCollectionFactory;
use Psr\Log\LoggerInterface;

/**
 * Finds every scheduled_at/recurring_schedule campaign trigger that is due right now and fires
 * it via CampaignDispatcher::dispatchScheduledTrigger() - Cron\DispatchScheduledCampaignTriggers's
 * whole job is calling this on a schedule (every 5 minutes, see etc/crontab.xml), so this class
 * carries all the actual due-ness logic.
 *
 * scheduled_at fires at most once ever, exactly when its own datetime has passed.
 * recurring_schedule fires every time the current time, on the store's own clock (config
 * timezone), matches its own cron expression, the same way Magento's own cron scheduler matches a
 * job's <schedule> (via
 * Magento\Cron\Model\Schedule::matchCronExpression() - reused here rather than adding a new
 * cron-expression-parsing dependency). Precision for both is bounded by how often THIS scanner
 * itself runs (every 5 minutes): a scheduled_at datetime fires at the first tick at or after it,
 * and a recurring_schedule fires at the first tick after a matching minute - each tick looks back
 * over the last RECURRING_CATCH_UP_MINUTES for the latest matching minute it hasn't fired for yet,
 * so a minute that isn't on a 5-minute boundary (e.g. "7 9 * * *"), or a tick Magento's cron ran
 * late, still fires instead of being silently skipped.
 *
 * Fire-tracking lives in a separate table (ScheduledTriggerState, keyed by
 * (campaign_id, trigger_event) + a hash of the trigger's own params) rather than on
 * ordo_campaign_trigger itself - see that table's own db_schema.xml comment for why:
 * CampaignSaveProcessor deletes and recreates every trigger row on every campaign save, which
 * would otherwise silently reset fire-tracking on an unrelated re-save (e.g. renaming the
 * campaign). Keying additionally on a hash of the params means an actual change to the
 * scheduled date/cron expression is correctly treated as a fresh, not-yet-fired config, since
 * its hash changes too - not something already fired under the old value.
 */
class ScheduledTriggerScanner
{
    /**
     * How far back each tick looks for a recurring_schedule minute it hasn't fired for yet - three
     * 5-minute ticks, so one late or missed tick is still caught. A longer outage isn't replayed:
     * a schedule missed by more than this is skipped rather than fired hours late.
     */
    private const int RECURRING_CATCH_UP_MINUTES = 15;

    private const array SCHEDULED_TRIGGER_EVENTS = [
        CampaignTriggerInterface::TRIGGER_SCHEDULED_AT,
        CampaignTriggerInterface::TRIGGER_RECURRING_SCHEDULE,
    ];

    /**
     * Lazily created once per scan() call and reused across every recurring_schedule trigger
     * matchesCronExpression() checks - Schedule::matchCronExpression() is a pure function of its
     * own arguments (no state carried between calls), so there's no need for cronScheduleFactory
     * to mint a fresh instance per trigger.
     */
    private ?\Magento\Cron\Model\Schedule $cronSchedule = null;

    public function __construct(
        private readonly CampaignTriggerCollectionFactory $campaignTriggerCollectionFactory,
        private readonly ScheduledTriggerState $scheduledTriggerState,
        private readonly CampaignDispatcher $campaignDispatcher,
        private readonly CronScheduleFactory $cronScheduleFactory,
        private readonly LoggerInterface $logger,
        private readonly TimezoneInterface $timezone
    ) {
    }

    /**
     * @return int Number of triggers fired.
     */
    public function scan(?\DateTimeImmutable $now = null): int
    {
        $now ??= new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $fired = 0;

        $triggers = $this->campaignTriggerCollectionFactory->create();
        $triggers->addTriggerEventsFilter(self::SCHEDULED_TRIGGER_EVENTS);
        $triggers->addEnabledCampaignFilter();

        // One batched SELECT for every campaign this scan will look at, instead of a separate
        // getState() query per trigger inside the loop below - this cron ticks every 5 minutes
        // (etc/crontab.xml), so with N scheduled/recurring triggers configured that used to mean
        // N round trips every tick.
        $campaignIds = [];
        foreach ($triggers as $trigger) {
            /** @var CampaignTrigger $trigger */
            $campaignIds[] = $trigger->getCampaignId();
        }
        $states = $this->scheduledTriggerState->getStatesForCampaigns($campaignIds);

        foreach ($triggers as $trigger) {
            /** @var CampaignTrigger $trigger */
            try {
                $state = $states[$trigger->getCampaignId() . ':' . $trigger->getTriggerEvent()] ?? null;
                if ($this->isDue($trigger, $now, $state) && $this->fire($trigger, $now)) {
                    $fired++;
                }
            } catch (\Throwable $e) {
                $this->logger->error(sprintf(
                    'Ordo_Automation: failed checking scheduled trigger #%d (campaign #%d): %s',
                    (int) $trigger->getEntityId(),
                    $trigger->getCampaignId(),
                    $e->getMessage()
                ));
            }
        }

        return $fired;
    }

    /**
     * @param array{config_hash: string, last_fired_at: string|null}|null $state this exact
     *  (campaign_id, trigger_event)'s current state - either the batch-preloaded snapshot
     *  (ScheduledTriggerState::getStatesForCampaigns()) for the cheap upfront filter, or a fresh
     *  single read (ScheduledTriggerState::getState()) for fire()'s own re-check once it holds
     *  this trigger's lock, since the batch snapshot could be stale by then.
     */
    private function isDue(CampaignTrigger $trigger, \DateTimeImmutable $now, ?array $state): bool
    {
        $configHash = hash('sha256', $trigger->getParamsJson());
        $alreadyFiredUnderThisConfig = $state !== null
            && $state['config_hash'] === $configHash
            && $state['last_fired_at'] !== null;

        if ($trigger->getTriggerEvent() === CampaignTriggerInterface::TRIGGER_SCHEDULED_AT) {
            if ($alreadyFiredUnderThisConfig) {
                return false;
            }

            // The admin types this in the store's timezone (the field's own label says so).
            $scheduledAt = $this->parseDateTime(
                (string) ($trigger->getParams()['scheduled_at'] ?? ''),
                new \DateTimeZone($this->timezone->getConfigTimezone())
            );
            return $scheduledAt instanceof \DateTimeImmutable && $scheduledAt <= $now;
        }

        // recurring_schedule: due when a minute in the catch-up window matches AND it hasn't
        // already fired at or after that minute (under this exact config) - last_fired_at is the
        // tick's own time, so a later tick seeing the same matched minute, or two runs within the
        // same minute, don't fire it twice.
        $cronExpression = (string) ($trigger->getParams()['cron_expression'] ?? '');
        $matchedMinute = $cronExpression !== ''
            ? $this->latestMatchingMinute($cronExpression, $now)
            : null;

        if (!$matchedMinute instanceof \DateTimeImmutable) {
            return false;
        }

        if ($alreadyFiredUnderThisConfig) {
            $lastFiredAt = $this->parseDateTime((string) $state['last_fired_at']);
            if ($lastFiredAt instanceof \DateTimeImmutable
                && $lastFiredAt->format('Y-m-d H:i') >= $matchedMinute->format('Y-m-d H:i')
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * The most recent minute in (now - RECURRING_CATCH_UP_MINUTES, now] the cron expression
     * matches, or null if none does.
     *
     * The admin types the expression in the store's timezone (like scheduled_at, and like
     * Magento's own cron matches its <schedule>), so each minute is matched on the store's local
     * clock - but the minute returned stays in $now's own (UTC) timeline, the same one
     * last_fired_at is written in, so isDue()'s "already fired for this minute" comparison never
     * runs backwards when the store's clock does (DST).
     *
     * When the clocks go back, an hour of local times happens twice. A fixed-hour schedule (e.g.
     * "30 2 * * *") must still fire once that night, so the second pass through a local minute is
     * not a match; an every-hour schedule (hour field "*") keeps firing through it, since skipping
     * it would leave an hour-long gap instead.
     */
    private function latestMatchingMinute(string $cronExpression, \DateTimeImmutable $now): ?\DateTimeImmutable
    {
        $storeTimezone = new \DateTimeZone($this->timezone->getConfigTimezone());
        $minute = $now->setTime((int) $now->format('H'), (int) $now->format('i'));

        for ($i = 0; $i < self::RECURRING_CATCH_UP_MINUTES; $i++) {
            $localMinute = $minute->setTimezone($storeTimezone);
            if ($this->matchesCronExpression($cronExpression, $localMinute)
                && !$this->isRepeatedLocalMinuteOfAFixedHourSchedule($cronExpression, $minute, $storeTimezone)
            ) {
                return $minute;
            }
            $minute = $minute->modify('-1 minute');
        }

        return null;
    }

    private function isRepeatedLocalMinuteOfAFixedHourSchedule(
        string $cronExpression,
        \DateTimeImmutable $minute,
        \DateTimeZone $storeTimezone
    ): bool {
        $hourField = $this->splitCronExpression($cronExpression)[1] ?? '*';

        return $hourField !== '*'
            && $minute->modify('-1 hour')->setTimezone($storeTimezone)->format('Y-m-d H:i')
                === $minute->setTimezone($storeTimezone)->format('Y-m-d H:i');
    }

    /**
     * Serializes against a genuinely overlapping scan via a per-(campaign_id, trigger_event)
     * MySQL named lock (ScheduledTriggerState::acquireLock()) - scan()'s own upfront isDue()
     * check runs against a batch-preloaded, already-possibly-stale snapshot, so once this lock is
     * held the due-ness is re-checked against a fresh single read before dispatching anything.
     * Without this, two overlapping runs (a manual "Run Now" racing the scheduled instance, or
     * one tick's scan still running when the next starts) could both pass the stale upfront check
     * before either claims, and both dispatch - firing a scheduled_at trigger more than once or a
     * recurring_schedule trigger twice in the same matching minute.
     *
     * Still claims (markFired()) AFTER a successful dispatch, not before: dispatchScheduledTrigger()
     * can genuinely throw for reasons scan()'s own catch block already treats as retry-next-tick
     * (e.g. a campaign deleted between the scan starting and this trigger being reached - see
     * CampaignDispatcherTest's own coverage) - claiming first would need every such failure to
     * explicitly roll the claim back to keep that same retry behavior, trading a simpler ordering
     * for new failure-path complexity to guard against a narrower risk (a hard process crash mid-
     * dispatch) that the lock above doesn't touch either way. The lock alone is what closes the
     * actual concurrency bug a full-repo review found; this ordering is deliberately unchanged.
     *
     * @return bool Whether this call actually fired the trigger (false if it lost the lock-and-
     *  recheck race, or the lock itself couldn't be acquired within the timeout).
     */
    private function fire(CampaignTrigger $trigger, \DateTimeImmutable $now): bool
    {
        $campaignId = $trigger->getCampaignId();
        $triggerEvent = $trigger->getTriggerEvent();

        if (!$this->scheduledTriggerState->acquireLock($campaignId, $triggerEvent)) {
            $this->logger->error(sprintf(
                'Ordo_Automation: could not acquire the scheduled-trigger lock for campaign #%d (%s) '
                . '- skipping this tick, will retry next scan.',
                $campaignId,
                $triggerEvent
            ));
            return false;
        }

        try {
            $freshState = $this->scheduledTriggerState->getState($campaignId, $triggerEvent);
            if (!$this->isDue($trigger, $now, $freshState)) {
                return false;
            }

            $nowFormatted = $now->format('Y-m-d H:i:s');

            $this->campaignDispatcher->dispatchScheduledTrigger($campaignId, [
                'trigger_event' => $triggerEvent,
                'now' => $nowFormatted,
            ]);

            $this->scheduledTriggerState->markFired(
                $campaignId,
                $triggerEvent,
                hash('sha256', $trigger->getParamsJson()),
                $nowFormatted
            );

            return true;
        } finally {
            $this->scheduledTriggerState->releaseLock($campaignId, $triggerEvent);
        }
    }

    private function matchesCronExpression(string $cronExpression, \DateTimeImmutable $now): bool
    {
        $parts = $this->splitCronExpression($cronExpression);

        if ($parts === null) {
            return false;
        }

        $schedule = $this->cronSchedule ??= $this->cronScheduleFactory->create();

        return $schedule->matchCronExpression($parts[0], (int) $now->format('i'))
            && $schedule->matchCronExpression($parts[1], (int) $now->format('H'))
            && $this->matchesCronExpressionDate($cronExpression, $now);
    }

    /**
     * Date-only half of matchesCronExpression() above (day/month/weekday, ignoring the
     * minute/hour fields) — reused by Block\Adminhtml\Campaign\ScheduleCalendar\
     * CampaignScheduleCalendarViewModel to plot which days in a visible month a
     * recurring_schedule trigger falls on, without re-implementing cron-expression matching.
     * Deliberately public: the calendar cares about which DAYS a schedule lands on, not whether
     * this exact minute is due.
     */
    public function matchesCronExpressionDate(string $cronExpression, \DateTimeImmutable $date): bool
    {
        $parts = $this->splitCronExpression($cronExpression);

        if ($parts === null) {
            return false;
        }

        $schedule = $this->cronSchedule ??= $this->cronScheduleFactory->create();

        return $schedule->matchCronExpression($parts[2], (int) $date->format('d'))
            && $schedule->matchCronExpression($parts[3], (int) $date->format('m'))
            // 'w' (0=Sunday..6=Saturday), matching Magento\Cron\Model\Schedule::trySchedule()'s
            // own weekday format for the exact same matchCronExpression() calls - not 'N'
            // (1=Monday..7=Sunday), which would silently misread every weekday field.
            && $schedule->matchCronExpression($parts[4], (int) $date->format('w'));
    }

    /**
     * @return string[]|null Exactly 5 whitespace-separated cron fields, or null if
     *  $cronExpression isn't shaped like one.
     */
    private function splitCronExpression(string $cronExpression): ?array
    {
        $parts = preg_split('/\s+/', trim($cronExpression));

        return is_array($parts) && count($parts) === 5 ? $parts : null;
    }

    private function parseDateTime(string $value, ?\DateTimeZone $timezone = null): ?\DateTimeImmutable
    {
        if ($value === '') {
            return null;
        }

        $parsed = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $value, $timezone ?? new \DateTimeZone('UTC'));
        return $parsed !== false ? $parsed : null;
    }
}
