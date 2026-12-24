<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Cron;

use Magento\Framework\Stdlib\DateTime\DateTime;
use Ordo\Automation\Cron\AbstractTriggerRowClaimedDispatchCron;
use Ordo\Automation\Model\CampaignDispatcher;
use Ordo\Automation\Model\CampaignTrigger;
use Ordo\Automation\Model\Cron\ReminderLogStore;
use Ordo\Automation\Model\Cron\RunTimeBudget;
use Ordo\Automation\Model\ResourceModel\Campaign\Trigger\Collection as TriggerCollection;
use Ordo\Automation\Model\ResourceModel\Campaign\Trigger\CollectionFactory as TriggerCollectionFactory;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The per-run cap and time budget the trigger-row crons share (segment blast, customer
 * inactive, anniversary): a run stops before claiming the next customer once either is used up,
 * and the customers it did not reach stay unclaimed for the next run.
 */
class AbstractTriggerRowClaimedDispatchCronRunLimitTest extends TestCase
{
    use MakesCronRunLoggerTrait;

    /** @var list<string> */
    private array $summaries = [];

    /** @var array<int, int[]> campaign id => customer ids dispatched */
    private array $dispatched = [];

    /** Campaign 1 is switched off once this many customers have it. */
    private ?int $switchedOffAfter = null;

    /**
     * @param array<int, int[]> $candidatesByCampaign campaign id => candidate customer ids
     * @param list<int> $timestamps what the clock returns on each read (the last value repeats)
     * @param array<int, true> $claimed customers who had the campaign before
     */
    private function makeCron(
        array $candidatesByCampaign,
        array $timestamps = [0],
        array $claimed = [],
        bool $claimWorks = true,
        bool $enabled = true
    ): AbstractTriggerRowClaimedDispatchCron {
        $triggers = [];
        foreach (array_keys($candidatesByCampaign) as $campaignId) {
            $trigger = $this->createStub(CampaignTrigger::class);
            $trigger->method('getCampaignId')->willReturn($campaignId);
            $trigger->method('getEntityId')->willReturn($campaignId);
            $triggers[] = $trigger;
        }
        $collection = $this->createStub(TriggerCollection::class);
        $collection->method('getIterator')->willReturn(new \ArrayIterator($triggers));
        $collectionFactory = $this->createStub(TriggerCollectionFactory::class);
        $collectionFactory->method('create')->willReturn($collection);

        $reminderLogStore = $this->createStub(ReminderLogStore::class);
        $reminderLogStore->method('fetchExistingIds')->willReturn($claimed);
        $reminderLogStore->method('claim')->willReturn($claimWorks);

        $dispatcher = $this->createStub(CampaignDispatcher::class);
        $dispatcher->method('dispatchScheduledTrigger')->willReturnCallback(
            function (int $campaignId, array $context): void {
                $this->dispatched[$campaignId][] = $context['customer_id'];
            }
        );

        $dispatcher->method('isSwitchedOff')->willReturnCallback(
            fn (int $campaignId): bool => $campaignId === 1
                && count($this->dispatched[1] ?? []) === $this->switchedOffAfter
        );

        $logger = $this->createStub(LoggerInterface::class);
        $logger->method('info')->willReturnCallback(function (string $message): void {
            $this->summaries[] = $message;
        });

        $clock = $this->createStub(DateTime::class);
        $clock->method('gmtTimestamp')->willReturnCallback(static function () use (&$timestamps): int {
            return count($timestamps) > 1 ? (int) array_shift($timestamps) : (int) $timestamps[0];
        });

        return new class (
            $candidatesByCampaign,
            $collectionFactory,
            $dispatcher,
            $reminderLogStore,
            $this->makeCronRunLogger($logger),
            new RunTimeBudget($clock),
            $enabled
        ) extends AbstractTriggerRowClaimedDispatchCron {
            /**
             * @param array<int, int[]> $candidatesByCampaign
             */
            public function __construct(
                private readonly array $candidatesByCampaign,
                TriggerCollectionFactory $collectionFactory,
                CampaignDispatcher $dispatcher,
                ReminderLogStore $reminderLogStore,
                \Ordo\Automation\Model\Cron\CronRunLogger $cronRunLogger,
                RunTimeBudget $runTimeBudget,
                private readonly bool $enabled
            ) {
                parent::__construct($collectionFactory, $dispatcher, $reminderLogStore, $cronRunLogger, $runTimeBudget);
            }

            protected function isEnabled(): bool
            {
                return $this->enabled;
            }

            protected function triggerEventCode(): string
            {
                return 'test_event';
            }

            protected function claimTable(): string
            {
                return 'test_claim';
            }

            protected function candidateCustomerIds(CampaignTrigger $trigger): ?array
            {
                $candidates = $this->candidatesByCampaign[$trigger->getCampaignId()];
                if ($candidates === [0]) {
                    throw new \RuntimeException('broken segment');
                }

                return $candidates;
            }

            protected function claimMatchConditions(CampaignTrigger $trigger): array
            {
                return [];
            }

            protected function claimInsertRow(CampaignTrigger $trigger, int $customerId): array
            {
                return ['customer_id' => $customerId];
            }
        };
    }

    public function testStopsAtTheDispatchCapAcrossTriggersAndSaysSo(): void
    {
        $this->makeCron([
            1 => range(1, 600),
            2 => range(601, 1200),
            3 => [5000],
        ])->execute();

        self::assertSame(1000, AbstractTriggerRowClaimedDispatchCron::MAX_DISPATCHES_PER_RUN);
        self::assertSame(range(1, 600), $this->dispatched[1]);
        self::assertSame(range(601, 1000), $this->dispatched[2]);
        self::assertArrayNotHasKey(3, $this->dispatched);
        self::assertSame([
            'Ordo_Automation: dispatched 1000 test_event trigger(s); stopped at the per-run limit, '
            . 'the rest follow on the next run.',
        ], $this->summaries);
    }

    public function testExactlyTheCapIsNotReportedAsStopped(): void
    {
        $this->makeCron([1 => range(1, 1000)])->execute();

        self::assertCount(1000, $this->dispatched[1]);
        self::assertSame(['Ordo_Automation: dispatched 1000 test_event trigger(s).'], $this->summaries);
    }

    public function testStopsOnceTheTimeBudgetIsUsedUp(): void
    {
        self::assertSame(240, AbstractTriggerRowClaimedDispatchCron::TIME_BUDGET_SECONDS);

        // deadline = 1000 + 240; customers 1 and 2 are checked before it, customer 3 exactly at it.
        $this->makeCron([1 => [1, 2, 3], 2 => [4]], [1000, 1000, 1239, 1240])->execute();

        self::assertSame([1 => [1, 2]], $this->dispatched);
        self::assertSame([
            'Ordo_Automation: dispatched 2 test_event trigger(s); stopped at the per-run limit, '
            . 'the rest follow on the next run.',
        ], $this->summaries);
    }

    public function testAskedToContinueOnlyWhenStoppedAtALimitAfterReachingSomebody(): void
    {
        $capped = $this->makeCron([1 => range(1, 1001)]);
        self::assertFalse($capped->shouldContinueNow());
        $capped->execute();
        self::assertTrue($capped->shouldContinueNow());

        $finished = $this->makeCron([1 => range(1, 1000)]);
        $finished->execute();
        self::assertFalse($finished->shouldContinueNow());

        $nobodyReached = $this->makeCron([1 => [1, 2]], [1000, 1000, 1240], claimWorks: false);
        $nobodyReached->execute();
        self::assertFalse($nobodyReached->shouldContinueNow());
    }

    public function testKnowsWhetherAnybodyIsStillWaitingWithoutDispatching(): void
    {
        self::assertTrue($this->makeCron([1 => [1], 2 => [1, 2]], claimed: [1 => true])->hasCustomersLeft());
        self::assertFalse($this->makeCron([1 => [1], 2 => []], claimed: [1 => true])->hasCustomersLeft());
        self::assertFalse($this->makeCron([1 => [1]], enabled: false)->hasCustomersLeft());
        self::assertSame([], $this->dispatched);
    }

    public function testABrokenSegmentDoesNotHideTheOthers(): void
    {
        self::assertTrue($this->makeCron([1 => [0], 2 => [7]])->hasCustomersLeft());
        self::assertFalse($this->makeCron([1 => [0]])->hasCustomersLeft());
    }

    public function testACampaignSwitchedOffHalfwayStopsAndTheNextOneStillRuns(): void
    {
        $this->switchedOffAfter = 2;
        $cron = $this->makeCron([1 => range(1, 5), 2 => [7]]);
        $cron->execute();

        self::assertSame([1 => [1, 2], 2 => [7]], $this->dispatched);
        self::assertFalse($cron->shouldContinueNow());
    }
}
