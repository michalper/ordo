<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Cron;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Ordo\Automation\Api\Data\CampaignTriggerInterface;
use Ordo\Automation\Cron\DispatchSegmentBlastCampaigns;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\CampaignDispatcher;
use Ordo\Automation\Model\CampaignTrigger;
use Ordo\Automation\Model\Cron\ReminderLogStore;
use Ordo\Automation\Model\Cron\RunTimeBudget;
use Ordo\Automation\Model\ResourceModel\Campaign\Trigger\Collection as TriggerCollection;
use Ordo\Automation\Model\ResourceModel\Campaign\Trigger\CollectionFactory as TriggerCollectionFactory;
use Ordo\Automation\Model\Queue\CampaignDispatchGuard;
use Ordo\Automation\Model\Queue\CampaignDispatchPublisher;
use Ordo\Automation\Model\Queue\LoadedCustomerReleaser;
use Ordo\Automation\Model\Segment\SegmentAudienceSizeRecalculator;
use Ordo\Automation\Model\Segment\SegmentMemberStore;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class DispatchSegmentBlastCampaignsTest extends TestCase
{
    use MakesCronRunLoggerTrait;

    /**
     * @param int $alreadyClaimedCount 0 = free to claim, >0 = already claimed (never re-fires)
     */
    private function makeConnection(int $alreadyClaimedCount = 0): AdapterInterface
    {
        $select = $this->createStub(\Magento\Framework\DB\Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('where')->willReturnSelf();

        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->method('quoteIdentifier')->willReturnCallback(fn (string $s) => "`{$s}`");
        $connection->method('quoteInto')->willReturnCallback(
            fn (string $text, $value) => str_replace('?', "'{$value}'", $text)
        );
        $connection->method('fetchOne')->willReturnCallback(
            fn ($query) => is_string($query) && str_contains($query, 'GET_LOCK') ? 1 : $alreadyClaimedCount
        );
        // The batched "already claimed" pre-filter - nobody pre-filtered out here, so every
        // member reaches claim()'s own atomic re-check.
        $connection->method('fetchCol')->willReturn([]);

        return $connection;
    }

    private function makeResourceConnection(AdapterInterface $connection): ResourceConnection
    {
        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        return $resourceConnection;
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

    private function makeTrigger(int $entityId, int $campaignId, string $paramsJson): CampaignTrigger
    {
        $trigger = $this->createStub(CampaignTrigger::class);
        $trigger->method('getEntityId')->willReturn($entityId);
        $trigger->method('getCampaignId')->willReturn($campaignId);
        $trigger->method('getParams')->willReturn(json_decode($paramsJson, true));

        return $trigger;
    }

    private function makeCron(
        Config $config,
        ResourceConnection $resourceConnection,
        TriggerCollectionFactory $triggerCollectionFactory,
        ?SegmentMemberStore $segmentMemberResolver = null,
        ?CampaignDispatcher $dispatcher = null,
        ?LoggerInterface $logger = null,
        string $storeTimezone = 'UTC',
        ?SegmentAudienceSizeRecalculator $recalculator = null,
        ?CampaignDispatchGuard $guard = null,
        ?CampaignDispatchPublisher $publisher = null,
        ?LoadedCustomerReleaser $releaser = null
    ): DispatchSegmentBlastCampaigns {
        if (!$recalculator instanceof \Ordo\Automation\Model\Segment\SegmentAudienceSizeRecalculator) {
            $recalculator = $this->createStub(SegmentAudienceSizeRecalculator::class);
            $recalculator->method('refreshMembershipIfOlderThan')->willReturn(true);
        }

        $timezone = $this->createStub(TimezoneInterface::class);
        $timezone->method('getConfigTimezone')->willReturn($storeTimezone);

        return new DispatchSegmentBlastCampaigns(
            $config,
            $triggerCollectionFactory,
            $recalculator,
            $segmentMemberResolver ?? $this->createStub(SegmentMemberStore::class),
            $dispatcher ?? $this->createStub(CampaignDispatcher::class),
            new ReminderLogStore($resourceConnection),
            $this->makeCronRunLogger($logger ?? $this->createStub(LoggerInterface::class)),
            $timezone,
            new RunTimeBudget($this->createStub(DateTime::class)),
            $guard ?? new CampaignDispatchGuard(),
            $publisher ?? $this->createStub(CampaignDispatchPublisher::class),
            $releaser ?? $this->createStub(LoadedCustomerReleaser::class)
        );
    }

    public function testExecuteSkipsEntirelyWhenDisabled(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isSegmentBlastTriggerEnabled')->willReturn(false);

        $triggerCollectionFactory = $this->createMock(TriggerCollectionFactory::class);
        $triggerCollectionFactory->expects(self::never())->method('create');

        $this->makeCron(
            $config,
            $this->createStub(ResourceConnection::class),
            $triggerCollectionFactory
        )->execute();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteDispatchesScheduledTriggerForEverySegmentMember(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isSegmentBlastTriggerEnabled')->willReturn(true);

        $trigger = $this->makeTrigger(1, 5, '{"segment_id": "3"}');
        $triggerCollectionFactory = $this->createMock(TriggerCollectionFactory::class);
        $triggerCollectionFactory->method('create')->willReturn($this->makeTriggerCollection([$trigger]));

        $resolver = $this->createMock(SegmentMemberStore::class);
        $resolver->expects(self::once())->method('fetchCustomerIds')->with(3)->willReturn([42]);

        $connection = $this->makeConnection();
        $connection->expects(self::once())->method('insert');

        $dispatcher = $this->createMock(CampaignDispatcher::class);
        $dispatcher->expects(self::once())->method('dispatchScheduledTrigger')
            ->with(5, [
                'customer_id' => 42,
                'trigger_event' => CampaignTriggerInterface::TRIGGER_SEGMENT_BLAST,
            ]);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')->with(self::stringContains('1 segment_blast'));

        $this->makeCron(
            $config,
            $this->makeResourceConnection($connection),
            $triggerCollectionFactory,
            $resolver,
            $dispatcher,
            $logger
        )->execute();
    }

    /**
     * No (or a non-numeric) segment_id must never resolve/dispatch - a misconfigured/incomplete
     * campaign save should fail closed.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteSkipsATriggerWithNoSegmentIdParam(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isSegmentBlastTriggerEnabled')->willReturn(true);

        $trigger = $this->makeTrigger(1, 5, '{}');
        $triggerCollectionFactory = $this->createMock(TriggerCollectionFactory::class);
        $triggerCollectionFactory->method('create')->willReturn($this->makeTriggerCollection([$trigger]));

        $resolver = $this->createMock(SegmentMemberStore::class);
        $resolver->expects(self::never())->method('fetchCustomerIds');

        $dispatcher = $this->createMock(CampaignDispatcher::class);
        $dispatcher->expects(self::never())->method('dispatchScheduledTrigger');

        $this->makeCron(
            $config,
            $this->createStub(ResourceConnection::class),
            $triggerCollectionFactory,
            $resolver,
            $dispatcher
        )->execute();
    }

    /**
     * scheduled_at in the future must not dispatch yet.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteSkipsATriggerNotYetDue(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isSegmentBlastTriggerEnabled')->willReturn(true);

        // makeCron()'s store timezone defaults to UTC.
        $future = gmdate('Y-m-d H:i:s', time() + 3600);
        $trigger = $this->makeTrigger(1, 5, json_encode(['segment_id' => '3', 'scheduled_at' => $future]));
        $triggerCollectionFactory = $this->createMock(TriggerCollectionFactory::class);
        $triggerCollectionFactory->method('create')->willReturn($this->makeTriggerCollection([$trigger]));

        $resolver = $this->createMock(SegmentMemberStore::class);
        $resolver->expects(self::never())->method('fetchCustomerIds');

        $this->makeCron(
            $config,
            $this->createStub(ResourceConnection::class),
            $triggerCollectionFactory,
            $resolver
        )->execute();
    }

    /**
     * The start time is labeled "store timezone". Ten minutes ago in a store far east of UTC
     * (UTC+14) is many hours in the future when read as UTC - it used to be held back that long.
     * Text that isn't a date must not send the blast to everybody at once.
     */
    #[AllowMockObjectsWithoutExpectations]
    #[DataProvider('storeLocalStartProvider')]
    public function testScheduledAtIsReadInTheStoreTimezone(string $scheduledAt, bool $expectedDue): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isSegmentBlastTriggerEnabled')->willReturn(true);

        $trigger = $this->makeTrigger(1, 5, json_encode(['segment_id' => '3', 'scheduled_at' => $scheduledAt]));
        $triggerCollectionFactory = $this->createMock(TriggerCollectionFactory::class);
        $triggerCollectionFactory->method('create')->willReturn($this->makeTriggerCollection([$trigger]));

        $resolver = $this->createMock(SegmentMemberStore::class);
        $resolver->expects($expectedDue ? self::once() : self::never())
            ->method('fetchCustomerIds')->willReturn([]);

        $this->makeCron(
            $config,
            $this->createStub(ResourceConnection::class),
            $triggerCollectionFactory,
            $resolver,
            null,
            null,
            'Pacific/Kiritimati'
        )->execute();
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function storeLocalStartProvider(): array
    {
        $storeNow = new \DateTimeImmutable('now', new \DateTimeZone('Pacific/Kiritimati'));

        return [
            'ten minutes ago, store time' => [$storeNow->modify('-10 minutes')->format('Y-m-d H:i:s'), true],
            'in ten minutes, store time' => [$storeNow->modify('+10 minutes')->format('Y-m-d H:i:s'), false],
            'not a date' => ['28/11/2026 at 9', false],
        ];
    }

    /**
     * A customer already claimed (dispatched before, on an earlier scan) must never dispatch
     * again - the whole point of the one-dispatch-per-pair-forever claim.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteDoesNotRedispatchAnAlreadyClaimedCustomer(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isSegmentBlastTriggerEnabled')->willReturn(true);

        $trigger = $this->makeTrigger(1, 5, '{"segment_id": "3"}');
        $triggerCollectionFactory = $this->createMock(TriggerCollectionFactory::class);
        $triggerCollectionFactory->method('create')->willReturn($this->makeTriggerCollection([$trigger]));

        $resolver = $this->createMock(SegmentMemberStore::class);
        $resolver->method('fetchCustomerIds')->willReturn([42]);

        $connection = $this->makeConnection(alreadyClaimedCount: 1);
        $connection->expects(self::never())->method('insert');

        $dispatcher = $this->createMock(CampaignDispatcher::class);
        $dispatcher->expects(self::never())->method('dispatchScheduledTrigger');

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')->with(self::stringContains('0 segment_blast'));

        $this->makeCron(
            $config,
            $this->makeResourceConnection($connection),
            $triggerCollectionFactory,
            $resolver,
            $dispatcher,
            $logger
        )->execute();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteRollsBackClaimAndLogsFailureWhenDispatchThrows(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isSegmentBlastTriggerEnabled')->willReturn(true);

        $trigger = $this->makeTrigger(1, 5, '{"segment_id": "3"}');
        $triggerCollectionFactory = $this->createMock(TriggerCollectionFactory::class);
        $triggerCollectionFactory->method('create')->willReturn($this->makeTriggerCollection([$trigger]));

        $resolver = $this->createMock(SegmentMemberStore::class);
        $resolver->method('fetchCustomerIds')->willReturn([42]);

        $connection = $this->makeConnection();
        $connection->expects(self::once())->method('insert');
        $connection->expects(self::once())->method('delete');

        $dispatcher = $this->createMock(CampaignDispatcher::class);
        $dispatcher->method('dispatchScheduledTrigger')->willThrowException(new \RuntimeException('boom'));

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error');

        $this->makeCron(
            $config,
            $this->makeResourceConnection($connection),
            $triggerCollectionFactory,
            $resolver,
            $dispatcher,
            $logger
        )->execute();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteContinuesOtherTriggersWhenOneThrowsWhileScanning(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isSegmentBlastTriggerEnabled')->willReturn(true);

        $brokenTrigger = $this->createStub(CampaignTrigger::class);
        $brokenTrigger->method('getEntityId')->willReturn(1);
        $brokenTrigger->method('getCampaignId')->willReturn(5);
        $brokenTrigger->method('getParams')->willThrowException(new \RuntimeException('corrupt params'));

        $goodTrigger = $this->makeTrigger(2, 6, '{"segment_id": "3"}');

        $triggerCollectionFactory = $this->createMock(TriggerCollectionFactory::class);
        $triggerCollectionFactory->method('create')->willReturn(
            $this->makeTriggerCollection([$brokenTrigger, $goodTrigger])
        );

        $resolver = $this->createMock(SegmentMemberStore::class);
        $resolver->method('fetchCustomerIds')->willReturn([42]);

        $connection = $this->makeConnection();

        $dispatcher = $this->createMock(CampaignDispatcher::class);
        $dispatcher->expects(self::once())->method('dispatchScheduledTrigger')->with(6, self::isArray());

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error');
        $logger->expects(self::once())->method('info')->with(self::stringContains('1 segment_blast'));

        $this->makeCron(
            $config,
            $this->makeResourceConnection($connection),
            $triggerCollectionFactory,
            $resolver,
            $dispatcher,
            $logger
        )->execute();
    }

    /**
     * Builds a connection whose fetchCol() (the batched "already claimed" pre-filter) answers from
     * $claimedIds for whichever chunk of ids the pre-filter's own IN (?) condition asked about,
     * and records every GET_LOCK (one per claim() call) and every pre-filter where() condition.
     *
     * @param int[] $claimedIds
     * @param array<int, array{string, mixed}> $whereCalls
     * @param int[] $prefilterChunkSizes
     */
    private function makePrefilterConnection(
        array $claimedIds,
        array &$whereCalls,
        int &$lockCount,
        array &$prefilterChunkSizes
    ): AdapterInterface {
        $lastInIds = [];
        $select = $this->createStub(\Magento\Framework\DB\Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('where')->willReturnCallback(
            function (string $condition, $value = null) use ($select, &$whereCalls, &$lastInIds) {
                $whereCalls[] = [$condition, $value];
                if (str_contains($condition, 'IN (?)')) {
                    $lastInIds = $value;
                }

                return $select;
            }
        );

        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->method('quoteIdentifier')->willReturnCallback(fn (string $s) => "`{$s}`");
        $connection->method('fetchCol')->willReturnCallback(
            function () use (&$lastInIds, &$prefilterChunkSizes, $claimedIds): array {
                $prefilterChunkSizes[] = count($lastInIds);

                // Strings, the way a real fetchCol() returns them.
                return array_map('strval', array_values(array_intersect($lastInIds, $claimedIds)));
            }
        );
        $connection->method('fetchOne')->willReturnCallback(
            function ($query) use (&$lockCount) {
                if (is_string($query) && str_contains($query, 'GET_LOCK')) {
                    $lockCount++;

                    return 1;
                }

                return 0;
            }
        );

        return $connection;
    }

    /**
     * Found via a performance audit: the blast stays enabled and is re-scanned every 5 minutes,
     * so members who already got it must be skipped by one batched lookup, not by a lock + count
     * per member on every scan. Only the not-yet-claimed member reaches claim().
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteSkipsAlreadyClaimedMembersWithoutClaimingThemAgain(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isSegmentBlastTriggerEnabled')->willReturn(true);

        $trigger = $this->makeTrigger(1, 5, '{"segment_id": "3"}');
        $triggerCollectionFactory = $this->createMock(TriggerCollectionFactory::class);
        $triggerCollectionFactory->method('create')->willReturn($this->makeTriggerCollection([$trigger]));

        $resolver = $this->createMock(SegmentMemberStore::class);
        $resolver->method('fetchCustomerIds')->willReturn([41, 42, 43]);

        $whereCalls = [];
        $lockCount = 0;
        $chunkSizes = [];
        $connection = $this->makePrefilterConnection([41, 43], $whereCalls, $lockCount, $chunkSizes);
        $connection->expects(self::once())->method('insert')
            ->with('ordo_segment_blast_trigger_claim', ['customer_id' => 42, 'campaign_id' => 5]);

        $dispatcher = $this->createMock(CampaignDispatcher::class);
        $dispatcher->expects(self::once())->method('dispatchScheduledTrigger')
            ->with(5, ['customer_id' => 42, 'trigger_event' => CampaignTriggerInterface::TRIGGER_SEGMENT_BLAST]);

        $this->makeCron(
            $config,
            $this->makeResourceConnection($connection),
            $triggerCollectionFactory,
            $resolver,
            $dispatcher
        )->execute();

        self::assertSame(1, $lockCount, 'Only the one not-yet-claimed member may take the claim lock.');
        self::assertSame([3], $chunkSizes);
        self::assertContains(['`customer_id` IN (?)', [41, 42, 43]], $whereCalls);
        self::assertContains(['campaign_id = ?', 5], $whereCalls);
        // claim()'s own atomic re-check is scoped to this one customer, not the whole campaign.
        self::assertContains(['customer_id = ?', 42], $whereCalls);
    }

    /**
     * The run summary counts only the members actually dispatched: a member whose dispatch failed
     * (claim rolled back) is not counted, every successful one is.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteSummaryCountsOnlySuccessfulDispatches(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isSegmentBlastTriggerEnabled')->willReturn(true);

        $trigger = $this->makeTrigger(1, 5, '{"segment_id": "3"}');
        $triggerCollectionFactory = $this->createMock(TriggerCollectionFactory::class);
        $triggerCollectionFactory->method('create')->willReturn($this->makeTriggerCollection([$trigger]));

        $resolver = $this->createMock(SegmentMemberStore::class);
        $resolver->method('fetchCustomerIds')->willReturn([41, 42, 43]);

        $dispatcher = $this->createMock(CampaignDispatcher::class);
        $dispatcher->method('dispatchScheduledTrigger')->willReturnCallback(
            function (int $campaignId, array $context): void {
                if ($context['customer_id'] === 42) {
                    throw new \RuntimeException('boom');
                }
            }
        );

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')
            ->with('Ordo_Automation: dispatched 2 segment_blast trigger(s).');

        $this->makeCron(
            $config,
            $this->makeResourceConnection($this->makeConnection()),
            $triggerCollectionFactory,
            $resolver,
            $dispatcher,
            $logger
        )->execute();
    }

    /**
     * A large segment is looked up in chunks of 1000 ids, never one huge IN () list.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteLooksUpExistingClaimsInChunksOfAThousand(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isSegmentBlastTriggerEnabled')->willReturn(true);

        $trigger = $this->makeTrigger(1, 5, '{"segment_id": "3"}');
        $triggerCollectionFactory = $this->createMock(TriggerCollectionFactory::class);
        $triggerCollectionFactory->method('create')->willReturn($this->makeTriggerCollection([$trigger]));

        $members = range(1, 2001);
        $resolver = $this->createMock(SegmentMemberStore::class);
        $resolver->method('fetchCustomerIds')->willReturn($members);

        $whereCalls = [];
        $lockCount = 0;
        $chunkSizes = [];
        $connection = $this->makePrefilterConnection($members, $whereCalls, $lockCount, $chunkSizes);

        $dispatcher = $this->createMock(CampaignDispatcher::class);
        $dispatcher->expects(self::never())->method('dispatchScheduledTrigger');

        $this->makeCron(
            $config,
            $this->makeResourceConnection($connection),
            $triggerCollectionFactory,
            $resolver,
            $dispatcher
        )->execute();

        self::assertSame([1000, 1000, 1], $chunkSizes);
        self::assertSame(0, $lockCount);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteRefreshesMembershipOlderThanAnHourBeforeReadingIt(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isSegmentBlastTriggerEnabled')->willReturn(true);
        $triggerCollectionFactory = $this->createStub(TriggerCollectionFactory::class);
        $triggerCollectionFactory->method('create')->willReturn(
            $this->makeTriggerCollection([$this->makeTrigger(1, 5, '{"segment_id": "3"}')])
        );

        $calls = [];
        $recalculator = $this->createMock(SegmentAudienceSizeRecalculator::class);
        $recalculator->expects(self::once())->method('refreshMembershipIfOlderThan')->with(3, 3600)
            ->willReturnCallback(static function () use (&$calls): bool {
                $calls[] = 'refresh';

                return true;
            });
        $store = $this->createMock(SegmentMemberStore::class);
        $store->expects(self::once())->method('fetchCustomerIds')->with(3)
            ->willReturnCallback(static function () use (&$calls): array {
                $calls[] = 'read';

                return [];
            });

        $this->makeCron(
            $config,
            $this->makeResourceConnection($this->makeConnection()),
            $triggerCollectionFactory,
            $store,
            null,
            null,
            'UTC',
            $recalculator
        )->execute();

        self::assertSame(3600, DispatchSegmentBlastCampaigns::MEMBERSHIP_MAX_AGE_SECONDS);
        self::assertSame(['refresh', 'read'], $calls);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteSkipsATriggerWhoseStaleSegmentIsBeingRecountedElsewhere(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isSegmentBlastTriggerEnabled')->willReturn(true);
        $triggerCollectionFactory = $this->createStub(TriggerCollectionFactory::class);
        $triggerCollectionFactory->method('create')->willReturn(
            $this->makeTriggerCollection([$this->makeTrigger(1, 5, '{"segment_id": "3"}')])
        );

        $recalculator = $this->createStub(SegmentAudienceSizeRecalculator::class);
        $recalculator->method('refreshMembershipIfOlderThan')->willReturn(false);
        $store = $this->createMock(SegmentMemberStore::class);
        $store->expects(self::never())->method('fetchCustomerIds');
        $dispatcher = $this->createMock(CampaignDispatcher::class);
        $dispatcher->expects(self::never())->method('dispatchScheduledTrigger');

        $this->makeCron(
            $config,
            $this->makeResourceConnection($this->makeConnection()),
            $triggerCollectionFactory,
            $store,
            $dispatcher,
            null,
            'UTC',
            $recalculator
        )->execute();
    }

    /**
     * @return array<string, array{\Throwable|null, int}>
     */
    public static function flushResults(): array
    {
        return [
            'published' => [null, 0],
            'queue down' => [new \RuntimeException('queue down'), 1],
        ];
    }

    /**
     * The customer got the campaign, so a queue error afterwards must not release the claim.
     */
    #[DataProvider('flushResults')]
    public function testTriggersCausedByTheBlastGoToTheBulkQueueAfterEveryCustomer(
        ?\Throwable $flushError,
        int $loggedErrors
    ): void {
        $config = $this->createStub(Config::class);
        $config->method('isSegmentBlastTriggerEnabled')->willReturn(true);
        $triggerCollectionFactory = $this->createStub(TriggerCollectionFactory::class);
        $triggerCollectionFactory->method('create')
            ->willReturn($this->makeTriggerCollection([$this->makeTrigger(1, 5, '{"segment_id": "3"}')]));
        $members = $this->createStub(SegmentMemberStore::class);
        $members->method('fetchCustomerIds')->willReturn([42]);
        $connection = $this->makeConnection();
        $connection->expects(self::once())->method('insert');
        $connection->expects(self::never())->method('delete');

        $guard = new CampaignDispatchGuard();
        $dispatcher = $this->createMock(CampaignDispatcher::class);
        $dispatcher->expects(self::once())->method('dispatchScheduledTrigger')->willReturnCallback(
            static fn () => self::assertTrue($guard->isConsuming())
        );
        $publisher = $this->createMock(CampaignDispatchPublisher::class);
        $publisher->expects(self::once())->method('flushDeferred')->with(true)->willReturnCallback(
            static function () use ($guard, $flushError): void {
                self::assertFalse($guard->isConsuming());
                if ($flushError instanceof \Throwable) {
                    throw $flushError;
                }
            }
        );
        $releaser = $this->createMock(LoadedCustomerReleaser::class);
        $releaser->expects(self::once())->method('release')->with(42);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::exactly($loggedErrors))->method('error');

        $this->makeCron(
            $config,
            $this->makeResourceConnection($connection),
            $triggerCollectionFactory,
            $members,
            $dispatcher,
            $logger,
            guard: $guard,
            publisher: $publisher,
            releaser: $releaser
        )->execute();
    }
}
