<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\Campaign;

use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Cron\Model\Schedule as CronSchedule;
use Magento\Cron\Model\ScheduleFactory as CronScheduleFactory;
use Ordo\Automation\Api\Data\CampaignTriggerInterface;
use Ordo\Automation\Model\Campaign\ScheduledTriggerScanner;
use Ordo\Automation\Model\CampaignDispatcher;
use Ordo\Automation\Model\CampaignTrigger;
use Ordo\Automation\Model\ResourceModel\Campaign\ScheduledTriggerState;
use Ordo\Automation\Model\ResourceModel\Campaign\Trigger\Collection as TriggerCollection;
use Ordo\Automation\Model\ResourceModel\Campaign\Trigger\CollectionFactory as TriggerCollectionFactory;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class ScheduledTriggerScannerTest extends TestCase
{
    private TriggerCollectionFactory $triggerCollectionFactory;
    private ScheduledTriggerState $scheduledTriggerState;
    private CampaignDispatcher $campaignDispatcher;
    private CronScheduleFactory $cronScheduleFactory;
    private LoggerInterface $logger;

    protected function setUp(): void
    {
        $this->triggerCollectionFactory = $this->createMock(TriggerCollectionFactory::class);
        $this->scheduledTriggerState = $this->createMock(ScheduledTriggerState::class);
        $this->scheduledTriggerState->method('acquireLock')->willReturn(true);
        $this->campaignDispatcher = $this->createMock(CampaignDispatcher::class);
        $this->cronScheduleFactory = $this->createMock(CronScheduleFactory::class);
        $this->logger = $this->createMock(LoggerInterface::class);
    }

    /**
     * Wires both the batch-preloaded state map (getStatesForCampaigns(), used for scan()'s own
     * cheap upfront filter) and the single fresh read fire() re-checks once it holds a trigger's
     * lock (getState()) from the same underlying map, so a test only states its states once and
     * both reads agree - exactly like the real resource model's two methods read the same table.
     *
     * @param array<string, array{config_hash: string, last_fired_at: string|null}> $states keyed
     *  "{campaign_id}:{trigger_event}", same shape ScheduledTriggerState::getStatesForCampaigns()
     *  returns.
     */
    private function configureStates(array $states): void
    {
        $this->scheduledTriggerState->method('getStatesForCampaigns')->willReturn($states);
        $this->scheduledTriggerState->method('getState')->willReturnCallback(
            fn (int $campaignId, string $triggerEvent): ?array => $states["$campaignId:$triggerEvent"] ?? null
        );
    }

    private function makeScanner(string $storeTimezone = 'UTC'): ScheduledTriggerScanner
    {
        $timezone = $this->createStub(TimezoneInterface::class);
        $timezone->method('getConfigTimezone')->willReturn($storeTimezone);

        return new ScheduledTriggerScanner(
            $this->triggerCollectionFactory,
            $this->scheduledTriggerState,
            $this->campaignDispatcher,
            $this->cronScheduleFactory,
            $this->logger,
            $timezone
        );
    }

    /**
     * The scheduled_at field is labeled "store timezone": 10:30 in Warsaw is 09:30 UTC, so at
     * 10:00 UTC it is already due - it used to be read as UTC and fired an hour late.
     */
    #[AllowMockObjectsWithoutExpectations]
    #[DataProvider('storeTimezoneProvider')]
    public function testScheduledAtIsReadInTheStoreTimezone(string $storeTimezone, bool $expectedToFire): void
    {
        $trigger = $this->makeTrigger(
            1,
            5,
            CampaignTriggerInterface::TRIGGER_SCHEDULED_AT,
            '{"scheduled_at": "2026-01-01 10:30:00"}'
        );
        $this->triggerCollectionFactory->method('create')->willReturn($this->makeTriggerCollection([$trigger]));
        $this->configureStates([]);

        $this->campaignDispatcher->expects($expectedToFire ? self::once() : self::never())
            ->method('dispatchScheduledTrigger');

        $now = new \DateTimeImmutable('2026-01-01 10:00:00', new \DateTimeZone('UTC'));
        self::assertSame($expectedToFire ? 1 : 0, $this->makeScanner($storeTimezone)->scan($now));
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function storeTimezoneProvider(): array
    {
        return [
            'Warsaw: 10:30 local is 09:30 UTC, already due' => ['Europe/Warsaw', true],
            'UTC: 10:30 is still in the future' => ['UTC', false],
            'New York: 10:30 local is 15:30 UTC, not due' => ['America/New_York', false],
        ];
    }

    /**
     * @param CampaignTrigger[] $triggers
     */
    private function makeTriggerCollection(array $triggers): TriggerCollection
    {
        $collection = $this->createStub(TriggerCollection::class);
        $collection->method('addTriggerEventsFilter')->willReturnSelf();
        $collection->method('addEnabledCampaignFilter')->willReturnSelf();
        $collection->method('getIterator')->willReturn(new \ArrayIterator($triggers));

        return $collection;
    }

    private function makeTrigger(
        int $entityId,
        int $campaignId,
        string $triggerEvent,
        string $paramsJson
    ): CampaignTrigger {
        $trigger = $this->createStub(CampaignTrigger::class);
        $trigger->method('getEntityId')->willReturn($entityId);
        $trigger->method('getCampaignId')->willReturn($campaignId);
        $trigger->method('getTriggerEvent')->willReturn($triggerEvent);
        $trigger->method('getParamsJson')->willReturn($paramsJson);
        $trigger->method('getParams')->willReturn(json_decode($paramsJson, true));

        return $trigger;
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testScheduledAtFiresOnceWhenTimeHasPassedAndNeverFiredBefore(): void
    {
        $trigger = $this->makeTrigger(
            1,
            5,
            CampaignTriggerInterface::TRIGGER_SCHEDULED_AT,
            '{"scheduled_at": "2026-01-01 00:00:00"}'
        );
        $this->triggerCollectionFactory->method('create')->willReturn($this->makeTriggerCollection([$trigger]));
        $this->configureStates([]);

        $this->campaignDispatcher->expects(self::once())->method('dispatchScheduledTrigger')
            ->with(5, self::callback(fn (array $context) => $context['trigger_event'] === 'scheduled_at'));
        $this->scheduledTriggerState->expects(self::once())->method('markFired')
            ->with(
                5,
                'scheduled_at',
                self::callback(fn ($v) => is_string($v)),
                self::callback(fn ($v) => is_string($v))
            );

        self::assertSame(1, $this->makeScanner()->scan());
    }

    /**
     * Regression: a genuinely overlapping scan (a manual "Run Now" racing the scheduled instance)
     * already holds this trigger's lock - acquireLock() times out, and this run must not fire it.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testScheduledAtDoesNotFireWhenTheTriggerLockCannotBeAcquired(): void
    {
        $trigger = $this->makeTrigger(
            1,
            5,
            CampaignTriggerInterface::TRIGGER_SCHEDULED_AT,
            '{"scheduled_at": "2026-01-01 00:00:00"}'
        );
        $this->triggerCollectionFactory->method('create')->willReturn($this->makeTriggerCollection([$trigger]));
        $this->scheduledTriggerState = $this->createMock(ScheduledTriggerState::class);
        $this->scheduledTriggerState->method('acquireLock')->willReturn(false);
        $this->scheduledTriggerState->method('getStatesForCampaigns')->willReturn([]);

        $this->campaignDispatcher->expects(self::never())->method('dispatchScheduledTrigger');
        $this->scheduledTriggerState->expects(self::never())->method('markFired');
        $this->logger->expects(self::once())->method('error');

        self::assertSame(0, $this->makeScanner()->scan());
    }

    /**
     * Regression: the upfront isDue() filter runs against the batch-preloaded, possibly-stale
     * $states snapshot - a concurrent run could have already claimed and fired this exact trigger
     * by the time this run acquires the lock. The fresh single-read re-check inside fire() must
     * catch this and skip, not trust the stale snapshot that got it past the upfront filter.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testScheduledAtDoesNotFireWhenAFreshRecheckShowsItWasAlreadyClaimedByAnotherRun(): void
    {
        $paramsJson = '{"scheduled_at": "2026-01-01 00:00:00"}';
        $trigger = $this->makeTrigger(1, 5, CampaignTriggerInterface::TRIGGER_SCHEDULED_AT, $paramsJson);
        $this->triggerCollectionFactory->method('create')->willReturn($this->makeTriggerCollection([$trigger]));
        // Upfront batch snapshot: never fired (passes the cheap pre-filter).
        $this->scheduledTriggerState->method('getStatesForCampaigns')->willReturn([]);
        // Fresh read once the lock is held: another run already claimed and fired it.
        $this->scheduledTriggerState->method('getState')->willReturn([
            'config_hash' => hash('sha256', $paramsJson),
            'last_fired_at' => '2026-01-01 00:05:00',
        ]);

        $this->campaignDispatcher->expects(self::never())->method('dispatchScheduledTrigger');
        $this->scheduledTriggerState->expects(self::never())->method('markFired');

        self::assertSame(0, $this->makeScanner()->scan());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testScheduledAtDoesNotFireWhenScheduledAtIsMissing(): void
    {
        $trigger = $this->makeTrigger(
            1,
            5,
            CampaignTriggerInterface::TRIGGER_SCHEDULED_AT,
            '{}'
        );
        $this->triggerCollectionFactory->method('create')->willReturn($this->makeTriggerCollection([$trigger]));
        $this->configureStates([]);

        $this->campaignDispatcher->expects(self::never())->method('dispatchScheduledTrigger');

        self::assertSame(0, $this->makeScanner()->scan());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testScheduledAtDoesNotFireAgainOnceAlreadyFiredUnderTheSameConfig(): void
    {
        $paramsJson = '{"scheduled_at": "2026-01-01 00:00:00"}';
        $trigger = $this->makeTrigger(1, 5, CampaignTriggerInterface::TRIGGER_SCHEDULED_AT, $paramsJson);
        $this->triggerCollectionFactory->method('create')->willReturn($this->makeTriggerCollection([$trigger]));
        $this->configureStates([
            '5:' . CampaignTriggerInterface::TRIGGER_SCHEDULED_AT => [
                'config_hash' => hash('sha256', $paramsJson),
                'last_fired_at' => '2026-01-01 00:05:00',
            ],
        ]);

        $this->campaignDispatcher->expects(self::never())->method('dispatchScheduledTrigger');

        self::assertSame(0, $this->makeScanner()->scan());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testScheduledAtFiresAgainWhenTheDateWasChangedSinceItLastFired(): void
    {
        $oldParamsJson = '{"scheduled_at": "2026-01-01 00:00:00"}';
        $newParamsJson = '{"scheduled_at": "2026-01-01 00:00:00"}'; // same value, different hash below on purpose
        $trigger = $this->makeTrigger(1, 5, CampaignTriggerInterface::TRIGGER_SCHEDULED_AT, $newParamsJson);
        $this->triggerCollectionFactory->method('create')->willReturn($this->makeTriggerCollection([$trigger]));
        // A stale hash (as if the date had been different before) proves a config change is
        // treated as not-yet-fired, not the literal string equality of the date itself.
        $this->configureStates([
            '5:' . CampaignTriggerInterface::TRIGGER_SCHEDULED_AT => [
                'config_hash' => hash('sha256', '{"scheduled_at": "2025-01-01 00:00:00"}'),
                'last_fired_at' => '2025-06-01 00:00:00',
            ],
        ]);

        $this->campaignDispatcher->expects(self::once())->method('dispatchScheduledTrigger');

        self::assertSame(1, $this->makeScanner()->scan());
        self::assertNotEmpty($oldParamsJson);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testScheduledAtDoesNotFireBeforeItsOwnTime(): void
    {
        $trigger = $this->makeTrigger(
            1,
            5,
            CampaignTriggerInterface::TRIGGER_SCHEDULED_AT,
            '{"scheduled_at": "2099-01-01 00:00:00"}'
        );
        $this->triggerCollectionFactory->method('create')->willReturn($this->makeTriggerCollection([$trigger]));
        $this->configureStates([]);

        $this->campaignDispatcher->expects(self::never())->method('dispatchScheduledTrigger');

        self::assertSame(0, $this->makeScanner()->scan());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testRecurringScheduleFiresWhenCronExpressionMatchesNow(): void
    {
        $trigger = $this->makeTrigger(
            1,
            5,
            CampaignTriggerInterface::TRIGGER_RECURRING_SCHEDULE,
            '{"cron_expression": "* * * * *"}'
        );
        $this->triggerCollectionFactory->method('create')->willReturn($this->makeTriggerCollection([$trigger]));
        $this->configureStates([]);

        $cronSchedule = $this->createStub(CronSchedule::class);
        $cronSchedule->method('matchCronExpression')->willReturn(true);
        $this->cronScheduleFactory->method('create')->willReturn($cronSchedule);

        $this->campaignDispatcher->expects(self::once())->method('dispatchScheduledTrigger');

        self::assertSame(1, $this->makeScanner()->scan());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testRecurringScheduleDoesNotFireWhenCronExpressionDoesNotMatch(): void
    {
        $trigger = $this->makeTrigger(
            1,
            5,
            CampaignTriggerInterface::TRIGGER_RECURRING_SCHEDULE,
            '{"cron_expression": "0 8 * * 1"}'
        );
        $this->triggerCollectionFactory->method('create')->willReturn($this->makeTriggerCollection([$trigger]));
        $this->configureStates([]);

        $cronSchedule = $this->createStub(CronSchedule::class);
        $cronSchedule->method('matchCronExpression')->willReturn(false);
        $this->cronScheduleFactory->method('create')->willReturn($cronSchedule);

        $this->campaignDispatcher->expects(self::never())->method('dispatchScheduledTrigger');

        self::assertSame(0, $this->makeScanner()->scan());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testRecurringScheduleDoesNotFireTwiceWithinTheSameMinute(): void
    {
        $paramsJson = '{"cron_expression": "* * * * *"}';
        $trigger = $this->makeTrigger(1, 5, CampaignTriggerInterface::TRIGGER_RECURRING_SCHEDULE, $paramsJson);
        $this->triggerCollectionFactory->method('create')->willReturn($this->makeTriggerCollection([$trigger]));

        $now = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:00');
        $this->configureStates([
            '5:' . CampaignTriggerInterface::TRIGGER_RECURRING_SCHEDULE => [
                'config_hash' => hash('sha256', $paramsJson),
                'last_fired_at' => $now,
            ],
        ]);

        $this->campaignDispatcher->expects(self::never())->method('dispatchScheduledTrigger');

        self::assertSame(0, $this->makeScanner()->scan());
    }

    /**
     * Magento's own cron-expression matcher, not a stub - it's a pure function of its arguments,
     * so the catch-up tests below can check real minute arithmetic.
     */
    private function useRealCronMatcher(): void
    {
        $this->cronScheduleFactory->method('create')->willReturn(
            $this->getMockBuilder(CronSchedule::class)->disableOriginalConstructor()->onlyMethods([])->getMock()
        );
    }

    /**
     * @param array{config_hash: string, last_fired_at: string|null}|null $state
     */
    private function scanRecurringAt(
        string $cronExpression,
        string $now,
        ?array $state = null,
        string $storeTimezone = 'UTC'
    ): int {
        $paramsJson = json_encode(['cron_expression' => $cronExpression], JSON_THROW_ON_ERROR);
        $trigger = $this->makeTrigger(1, 5, CampaignTriggerInterface::TRIGGER_RECURRING_SCHEDULE, $paramsJson);
        $this->triggerCollectionFactory->method('create')->willReturn($this->makeTriggerCollection([$trigger]));
        $this->configureStates($state === null ? [] : [
            '5:' . CampaignTriggerInterface::TRIGGER_RECURRING_SCHEDULE => $state + ['config_hash' => hash('sha256', $paramsJson)],
        ]);
        $this->useRealCronMatcher();

        return $this->makeScanner($storeTimezone)->scan(new \DateTimeImmutable($now, new \DateTimeZone('UTC')));
    }

    /**
     * The admin types the cron expression in the store's timezone: "every Monday at 08:00" in
     * Warsaw (UTC+1 in winter) is 07:00 UTC. It used to be matched against UTC and fired at
     * 09:00 Warsaw time instead.
     *
     * @param array{last_fired_at: string|null}|null $state
     */
    #[AllowMockObjectsWithoutExpectations]
    #[DataProvider('recurringStoreTimezoneProvider')]
    public function testRecurringScheduleIsMatchedOnTheStoreClock(
        string $cronExpression,
        string $nowUtc,
        string $storeTimezone,
        ?array $state,
        int $expectedFired
    ): void {
        $this->campaignDispatcher->expects(self::exactly($expectedFired))->method('dispatchScheduledTrigger');

        self::assertSame($expectedFired, $this->scanRecurringAt($cronExpression, $nowUtc, $state, $storeTimezone));
    }

    /**
     * @return array<string, array{string, string, string, array{last_fired_at: string|null}|null, int}>
     */
    public static function recurringStoreTimezoneProvider(): array
    {
        return [
            'Warsaw winter: Monday 08:00 local is 07:00 UTC' =>
                ['0 8 * * 1', '2026-12-14 07:00:00', 'Europe/Warsaw', null, 1],
            'Warsaw winter: 08:00 UTC is already 09:00 local' =>
                ['0 8 * * 1', '2026-12-14 08:00:00', 'Europe/Warsaw', null, 0],
            'Warsaw summer: Monday 08:00 local is 06:00 UTC' =>
                ['0 8 * * 1', '2026-06-15 06:00:00', 'Europe/Warsaw', null, 1],
            'Warsaw: Monday 00:30 local is still Sunday in UTC' =>
                ['30 0 * * 1', '2026-12-13 23:30:00', 'Europe/Warsaw', null, 1],
            'New York: Monday 08:00 local is 13:00 UTC' =>
                ['0 8 * * 1', '2026-12-14 13:00:00', 'America/New_York', null, 1],
            // 2026-10-25: Warsaw goes from 03:00 CEST back to 02:00 CET (01:00 UTC), so 02:30
            // local happens at 00:30 UTC and again at 01:30 UTC.
            'clocks back: a 02:30 schedule fires at the first 02:30' =>
                ['30 2 * * *', '2026-10-25 00:30:00', 'Europe/Warsaw', null, 1],
            'clocks back: and not again at the repeated 02:30' =>
                ['30 2 * * *', '2026-10-25 01:30:00', 'Europe/Warsaw', ['last_fired_at' => '2026-10-25 00:30:00'], 0],
            'clocks back: an every-hour schedule keeps firing through the repeated hour' =>
                ['30 * * * *', '2026-10-25 01:30:00', 'Europe/Warsaw', ['last_fired_at' => '2026-10-25 00:30:00'], 1],
            'clocks back: the hour after the repeat is a normal 03:30' =>
                ['30 3 * * *', '2026-10-25 02:30:00', 'Europe/Warsaw', null, 1],
        ];
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testRecurringScheduleWithNoCronExpressionNeverFires(): void
    {
        $this->campaignDispatcher->expects(self::never())->method('dispatchScheduledTrigger');

        self::assertSame(0, $this->scanRecurringAt('', '2026-12-15 09:10:00'));
    }

    /**
     * The scan cron runs every 5 minutes, so minute 7 is never a tick minute - it used to never
     * fire at all.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testRecurringScheduleOffTheFiveMinuteGridFiresAtTheNextTick(): void
    {
        $this->campaignDispatcher->expects(self::once())->method('dispatchScheduledTrigger');

        self::assertSame(1, $this->scanRecurringAt('7 9 * * *', '2026-12-15 09:10:00'));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testRecurringScheduleStillFiresWhenTheTickRunsLate(): void
    {
        $this->campaignDispatcher->expects(self::once())->method('dispatchScheduledTrigger');

        self::assertSame(1, $this->scanRecurringAt('30 9 * * *', '2026-12-15 09:31:00'));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testRecurringScheduleDoesNotFireAgainAtTheFollowingTickForTheSameMatchedMinute(): void
    {
        $this->campaignDispatcher->expects(self::never())->method('dispatchScheduledTrigger');

        self::assertSame(0, $this->scanRecurringAt('7 9 * * *', '2026-12-15 09:15:00', [
            'last_fired_at' => '2026-12-15 09:10:00',
        ]));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testRecurringScheduleFiresAgainOnItsNextOccurrence(): void
    {
        $this->campaignDispatcher->expects(self::once())->method('dispatchScheduledTrigger');

        self::assertSame(1, $this->scanRecurringAt('7 9 * * *', '2026-12-16 09:10:00', [
            'last_fired_at' => '2026-12-15 09:10:00',
        ]));
    }

    /**
     * A schedule missed by longer than the catch-up window is skipped, not fired hours late.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testRecurringScheduleMissedByMoreThanTheCatchUpWindowIsNotFired(): void
    {
        $this->campaignDispatcher->expects(self::never())->method('dispatchScheduledTrigger');

        self::assertSame(0, $this->scanRecurringAt('7 9 * * *', '2026-12-15 09:30:00'));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testRecurringScheduleWithAnUnreadableLastFiredTimeIsTreatedAsNotFiredYet(): void
    {
        $this->campaignDispatcher->expects(self::once())->method('dispatchScheduledTrigger');

        self::assertSame(1, $this->scanRecurringAt('7 9 * * *', '2026-12-15 09:10:00', [
            'last_fired_at' => 'not a date',
        ]));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testMalformedCronExpressionIsTreatedAsNotDueRatherThanThrowing(): void
    {
        $trigger = $this->makeTrigger(
            1,
            5,
            CampaignTriggerInterface::TRIGGER_RECURRING_SCHEDULE,
            '{"cron_expression": "not a cron expression"}'
        );
        $this->triggerCollectionFactory->method('create')->willReturn($this->makeTriggerCollection([$trigger]));
        $this->configureStates([]);

        $this->campaignDispatcher->expects(self::never())->method('dispatchScheduledTrigger');

        self::assertSame(0, $this->makeScanner()->scan());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testStateIsFetchedInOneBatchedCallRatherThanOncePerTrigger(): void
    {
        $triggers = [
            $this->makeTrigger(1, 5, CampaignTriggerInterface::TRIGGER_SCHEDULED_AT, '{"scheduled_at": "2099-01-01 00:00:00"}'),
            $this->makeTrigger(2, 6, CampaignTriggerInterface::TRIGGER_SCHEDULED_AT, '{"scheduled_at": "2099-01-01 00:00:00"}'),
            $this->makeTrigger(3, 7, CampaignTriggerInterface::TRIGGER_SCHEDULED_AT, '{"scheduled_at": "2099-01-01 00:00:00"}'),
        ];
        $this->triggerCollectionFactory->method('create')->willReturn($this->makeTriggerCollection($triggers));

        $this->scheduledTriggerState->expects(self::once())->method('getStatesForCampaigns')
            ->with([5, 6, 7])
            ->willReturn([]);

        self::assertSame(0, $this->makeScanner()->scan());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCronScheduleIsCreatedOnceAndReusedAcrossMultipleRecurringTriggers(): void
    {
        $triggers = [
            $this->makeTrigger(1, 5, CampaignTriggerInterface::TRIGGER_RECURRING_SCHEDULE, '{"cron_expression": "* * * * *"}'),
            $this->makeTrigger(2, 6, CampaignTriggerInterface::TRIGGER_RECURRING_SCHEDULE, '{"cron_expression": "* * * * *"}'),
        ];
        $this->triggerCollectionFactory->method('create')->willReturn($this->makeTriggerCollection($triggers));
        $this->configureStates([]);

        $cronSchedule = $this->createStub(CronSchedule::class);
        $cronSchedule->method('matchCronExpression')->willReturn(true);
        $this->cronScheduleFactory->expects(self::once())->method('create')->willReturn($cronSchedule);

        self::assertSame(2, $this->makeScanner()->scan());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testAFailingTriggerIsLoggedAndDoesNotAbortTheRestOfTheScan(): void
    {
        $goodTrigger = $this->makeTrigger(
            1,
            5,
            CampaignTriggerInterface::TRIGGER_SCHEDULED_AT,
            '{"scheduled_at": "2026-01-01 00:00:00"}'
        );
        $badTrigger = $this->makeTrigger(
            2,
            6,
            CampaignTriggerInterface::TRIGGER_SCHEDULED_AT,
            '{"scheduled_at": "2026-01-01 00:00:00"}'
        );
        $this->triggerCollectionFactory->method('create')->willReturn(
            $this->makeTriggerCollection([$badTrigger, $goodTrigger])
        );
        $this->configureStates([]);

        // Simulates campaign #6's own dispatch blowing up (e.g. a deleted campaign/DB error) -
        // isDue()'s own state lookup is now a single batched query up front (see
        // getStatesForCampaigns() above), so per-trigger failure isolation is exercised via the
        // dispatch step instead, not via one campaign's state lookup throwing.
        $this->campaignDispatcher->method('dispatchScheduledTrigger')->willReturnCallback(
            function (int $campaignId) {
                if ($campaignId === 6) {
                    throw new \RuntimeException('Campaign no longer exists');
                }
            }
        );

        $this->logger->expects(self::once())->method('error');

        self::assertSame(1, $this->makeScanner()->scan());
    }

    /**
     * matchesCronExpressionDate() is the date-only half reused by
     * Block\Adminhtml\Campaign\ScheduleCalendar\CampaignScheduleCalendarViewModel to expand a
     * recurring_schedule trigger across a visible month — it must ignore the minute/hour fields
     * entirely (a day either matches the day/month/weekday fields or it doesn't).
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testMatchesCronExpressionDateIgnoresMinuteAndHourFields(): void
    {
        $cronSchedule = $this->createStub(CronSchedule::class);
        $cronSchedule->method('matchCronExpression')->willReturn(true);
        $this->cronScheduleFactory->method('create')->willReturn($cronSchedule);

        $date = new \DateTimeImmutable('2026-11-30 00:00:00', new \DateTimeZone('UTC'));

        self::assertTrue($this->makeScanner()->matchesCronExpressionDate('30 14 * * *', $date));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testMatchesCronExpressionDateReturnsFalseWhenDayMonthOrWeekdayDoesNotMatch(): void
    {
        $cronSchedule = $this->createStub(CronSchedule::class);
        $cronSchedule->method('matchCronExpression')->willReturn(false);
        $this->cronScheduleFactory->method('create')->willReturn($cronSchedule);

        $date = new \DateTimeImmutable('2026-11-30 00:00:00', new \DateTimeZone('UTC'));

        self::assertFalse($this->makeScanner()->matchesCronExpressionDate('0 8 * * 1', $date));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testMatchesCronExpressionDateReturnsFalseForAMalformedExpression(): void
    {
        self::assertFalse($this->makeScanner()->matchesCronExpressionDate('not a cron expression', new \DateTimeImmutable('now')));
    }
}
