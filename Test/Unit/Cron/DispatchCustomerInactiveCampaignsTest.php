<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Cron;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\Framework\DB\Select;
use Ordo\Automation\Api\Data\CampaignTriggerInterface;
use Ordo\Automation\Cron\DispatchCustomerInactiveCampaigns;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\CampaignDispatcher;
use Ordo\Automation\Model\CampaignTrigger;
use Ordo\Automation\Model\Cron\ReminderLogStore;
use Ordo\Automation\Model\Cron\RunTimeBudget;
use Ordo\Automation\Model\ResourceModel\Campaign\Trigger\Collection as TriggerCollection;
use Ordo\Automation\Model\ResourceModel\Campaign\Trigger\CollectionFactory as TriggerCollectionFactory;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class DispatchCustomerInactiveCampaignsTest extends TestCase
{
    use MakesCronRunLoggerTrait;
    use MakesStoreSettingGroupsTrait;

    /** @var array<int, array{string, mixed}> every Select::where() call, in order */
    private array $whereCalls = [];

    /** @var array<int, array<int, mixed>> every Select::from() call's arguments, in order */
    private array $fromCalls = [];

    /** @var array<int, array<int, mixed>> every Select::joinLeft() call's arguments, in order */
    private array $joinLeftCalls = [];

    /** @var array<int, array{string, mixed}> every Select::having() call, in order */
    private array $havingCalls = [];

    private function makeSelect(): Select
    {
        $select = $this->createStub(Select::class);
        $select->method('from')->willReturnCallback(function (...$args) use (&$select) {
            $this->fromCalls[] = $args;

            return $select;
        });
        $select->method('joinLeft')->willReturnCallback(function (...$args) use (&$select) {
            $this->joinLeftCalls[] = $args;

            return $select;
        });
        $select->method('where')->willReturnCallback(function (string $condition, $value = null) use (&$select) {
            $this->whereCalls[] = [$condition, $value];

            return $select;
        });
        $select->method('group')->willReturnSelf();
        $select->method('having')->willReturnCallback(function (string $condition, $value = null) use (&$select) {
            $this->havingCalls[] = [$condition, $value];

            return $select;
        });

        return $select;
    }

    /**
     * @param int[] $inactiveCustomerIds
     */
    private function makeConnection(array $inactiveCustomerIds, int $alreadyFiredCount = 0): AdapterInterface
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->method('quoteIdentifier')->willReturnCallback(fn (string $s) => "`{$s}`");
        $connection->method('quoteInto')->willReturnCallback(
            fn (string $text, $value) => str_replace('?', "'{$value}'", $text)
        );
        // fetchCol() alternates: the candidate scan, then the batched "already claimed" pre-filter
        // for those candidates (none already claimed, so every candidate reaches claim()).
        $fetchColCalls = 0;
        $connection->method('fetchCol')->willReturnCallback(
            function () use (&$fetchColCalls, $inactiveCustomerIds): array {
                return $fetchColCalls++ % 2 === 0 ? $inactiveCustomerIds : [];
            }
        );
        // ReminderLogStore::claim(): the GET_LOCK acquisition succeeds, and its re-check counts
        // $alreadyFiredCount matching claim rows (0 = free to claim/still outside the cooldown).
        $connection->method('fetchOne')->willReturnCallback(
            fn ($query) => is_string($query) && str_contains($query, 'GET_LOCK') ? 1 : $alreadyFiredCount
        );

        return $connection;
    }

    private function makeResourceConnection(AdapterInterface $connection): ResourceConnection
    {
        $resourceConnection = $this->createMock(ResourceConnection::class);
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
        ?CampaignDispatcher $dispatcher = null,
        ?LoggerInterface $logger = null
    ): DispatchCustomerInactiveCampaigns {
        return new DispatchCustomerInactiveCampaigns(
            $config,
            $resourceConnection,
            $triggerCollectionFactory,
            $dispatcher ?? $this->createStub(CampaignDispatcher::class),
            new ReminderLogStore($resourceConnection),
            $this->makeCronRunLogger($logger ?? $this->createStub(LoggerInterface::class)),
            new RunTimeBudget($this->createStub(DateTime::class)),
            $this->makeStoreSettingGroups(),
            $this->makeCustomerStoreFilter()
        );
    }

    public function testExecuteSkipsEntirelyWhenDisabled(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isCustomerInactiveTriggerEnabled')->willReturn(false);

        $triggerCollectionFactory = $this->createMock(TriggerCollectionFactory::class);
        $triggerCollectionFactory->expects(self::never())->method('create');

        $this->makeCron(
            $config,
            $this->createStub(ResourceConnection::class),
            $triggerCollectionFactory
        )->execute();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteDispatchesScheduledTriggerForEachInactiveCustomer(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isCustomerInactiveTriggerEnabled')->willReturn(true);
        $config->method('getCustomerInactiveRefireCooldownDays')->willReturn(30);

        $trigger = $this->makeTrigger(1, 5, '{"days": "30"}');
        $triggerCollectionFactory = $this->createMock(TriggerCollectionFactory::class);
        $triggerCollectionFactory->method('create')->willReturn($this->makeTriggerCollection([$trigger]));

        $connection = $this->makeConnection([42]);
        $connection->expects(self::once())->method('insert');

        $dispatcher = $this->createMock(CampaignDispatcher::class);
        $dispatcher->expects(self::once())->method('dispatchScheduledTrigger')
            ->with(5, [
                'customer_id' => 42,
                'trigger_event' => CampaignTriggerInterface::TRIGGER_CUSTOMER_INACTIVE,
            ]);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')->with(self::stringContains('1 customer_inactive'));

        $this->makeCron(
            $config,
            $this->makeResourceConnection($connection),
            $triggerCollectionFactory,
            $dispatcher,
            $logger
        )->execute();
    }

    /**
     * A trigger with no (or a zero/non-numeric) days param must never scan or dispatch at all -
     * a misconfigured/incomplete campaign save should fail closed, not scan with some implicit
     * default threshold.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteSkipsATriggerWithNoDaysParam(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isCustomerInactiveTriggerEnabled')->willReturn(true);

        $trigger = $this->makeTrigger(1, 5, '{}');
        $triggerCollectionFactory = $this->createMock(TriggerCollectionFactory::class);
        $triggerCollectionFactory->method('create')->willReturn($this->makeTriggerCollection([$trigger]));

        $resourceConnection = $this->createMock(ResourceConnection::class);
        $resourceConnection->expects(self::never())->method('getConnection');

        $dispatcher = $this->createMock(CampaignDispatcher::class);
        $dispatcher->expects(self::never())->method('dispatchScheduledTrigger');

        $this->makeCron($config, $resourceConnection, $triggerCollectionFactory, $dispatcher)->execute();
    }

    /**
     * Still within the refire cooldown since this (customer, campaign) pair last fired - must not
     * dispatch again yet.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteDoesNotRefireWithinTheCooldownWindow(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isCustomerInactiveTriggerEnabled')->willReturn(true);
        $config->method('getCustomerInactiveRefireCooldownDays')->willReturn(30);

        $trigger = $this->makeTrigger(1, 5, '{"days": "30"}');
        $triggerCollectionFactory = $this->createMock(TriggerCollectionFactory::class);
        $triggerCollectionFactory->method('create')->willReturn($this->makeTriggerCollection([$trigger]));

        $connection = $this->makeConnection([42], alreadyFiredCount: 1);
        $connection->expects(self::never())->method('insert');

        $dispatcher = $this->createMock(CampaignDispatcher::class);
        $dispatcher->expects(self::never())->method('dispatchScheduledTrigger');

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')->with(self::stringContains('0 customer_inactive'));

        $this->makeCron(
            $config,
            $this->makeResourceConnection($connection),
            $triggerCollectionFactory,
            $dispatcher,
            $logger
        )->execute();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteRollsBackClaimAndLogsFailureWhenDispatchThrows(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isCustomerInactiveTriggerEnabled')->willReturn(true);
        $config->method('getCustomerInactiveRefireCooldownDays')->willReturn(30);

        $trigger = $this->makeTrigger(1, 5, '{"days": "30"}');
        $triggerCollectionFactory = $this->createMock(TriggerCollectionFactory::class);
        $triggerCollectionFactory->method('create')->willReturn($this->makeTriggerCollection([$trigger]));

        $connection = $this->makeConnection([42]);
        $connection->expects(self::once())->method('insert');
        // Regression: the rollback must match ONLY the one claim row this call just inserted
        // (via its own fired_at), not the customer+campaign pair's whole history - this table is
        // a plain append-only log (a customer can leave and re-enter inactivity more than once),
        // so an omitted fired_at in the delete's WHERE would silently wipe every past fire for
        // this pair on a single transient dispatch failure.
        $connection->expects(self::once())->method('delete')
            ->with(self::anything(), self::stringContains('`fired_at` ='));

        $dispatcher = $this->createMock(CampaignDispatcher::class);
        $dispatcher->method('dispatchScheduledTrigger')->willThrowException(new \RuntimeException('boom'));

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error');

        $this->makeCron(
            $config,
            $this->makeResourceConnection($connection),
            $triggerCollectionFactory,
            $dispatcher,
            $logger
        )->execute();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteContinuesOtherTriggersWhenOneThrowsWhileScanning(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isCustomerInactiveTriggerEnabled')->willReturn(true);
        $config->method('getCustomerInactiveRefireCooldownDays')->willReturn(30);

        $brokenTrigger = $this->createStub(CampaignTrigger::class);
        $brokenTrigger->method('getEntityId')->willReturn(1);
        $brokenTrigger->method('getCampaignId')->willReturn(5);
        $brokenTrigger->method('getParams')->willThrowException(new \RuntimeException('corrupt params'));

        $goodTrigger = $this->makeTrigger(2, 6, '{"days": "30"}');

        $triggerCollectionFactory = $this->createMock(TriggerCollectionFactory::class);
        $triggerCollectionFactory->method('create')->willReturn(
            $this->makeTriggerCollection([$brokenTrigger, $goodTrigger])
        );

        $connection = $this->makeConnection([42]);

        $dispatcher = $this->createMock(CampaignDispatcher::class);
        $dispatcher->expects(self::once())->method('dispatchScheduledTrigger')->with(6, self::isArray());

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error');
        $logger->expects(self::once())->method('info')->with(self::stringContains('1 customer_inactive'));

        $this->makeCron(
            $config,
            $this->makeResourceConnection($connection),
            $triggerCollectionFactory,
            $dispatcher,
            $logger
        )->execute();
    }

    /**
     * The batched "already claimed" pre-filter must use exactly the claim's own match: same
     * campaign, fired within the re-fire cooldown window - otherwise it would skip customers
     * claim() itself would let through.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteLooksUpExistingClaimsWithinTheCooldownWindow(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isCustomerInactiveTriggerEnabled')->willReturn(true);
        $config->method('getCustomerInactiveRefireCooldownDays')->willReturn(30);

        $trigger = $this->makeTrigger(1, 5, '{"days": "60"}');
        $triggerCollectionFactory = $this->createMock(TriggerCollectionFactory::class);
        $triggerCollectionFactory->method('create')->willReturn($this->makeTriggerCollection([$trigger]));

        $connection = $this->makeConnection([42]);
        $connection->expects(self::once())->method('insert')->with(
            'ordo_customer_inactive_trigger_claim',
            self::callback(
                fn (array $row): bool => $row['customer_id'] === 42 && $row['campaign_id'] === 5
                    && abs(strtotime($row['fired_at']) - time()) < 60
            )
        );

        $this->makeCron(
            $config,
            $this->makeResourceConnection($connection),
            $triggerCollectionFactory
        )->execute();

        self::assertContains(['`customer_id` IN (?)', [42]], $this->whereCalls);
        self::assertContains(['campaign_id = ?', 5], $this->whereCalls);
        $cutoffs = array_values(array_filter($this->whereCalls, fn (array $c): bool => $c[0] === 'fired_at >= ?'));
        self::assertNotEmpty($cutoffs);
        self::assertLessThan(60, abs(strtotime($cutoffs[0][1]) - strtotime('-30 days')));
    }

    /**
     * Regression: a customer who never came back must get the campaign once per inactivity
     * spell, not again every time the refire cooldown passes - the candidate scan drops anyone
     * this campaign already fired for since their last order (or registration).
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testCandidateScanSkipsCustomersAlreadyFiredForSinceTheirLastActivity(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isCustomerInactiveTriggerEnabled')->willReturn(true);
        $config->method('getCustomerInactiveRefireCooldownDays')->willReturn(30);

        $trigger = $this->makeTrigger(1, 5, '{"days": "60"}');
        $triggerCollectionFactory = $this->createMock(TriggerCollectionFactory::class);
        $triggerCollectionFactory->method('create')->willReturn($this->makeTriggerCollection([$trigger]));

        $this->makeCron(
            $config,
            $this->makeResourceConnection($this->makeConnection([])),
            $triggerCollectionFactory
        )->execute();

        self::assertSame(
            [['c' => 'customer_entity'], ['entity_id', 'registered_at' => 'created_at']],
            array_slice($this->fromCalls[0], 0, 2)
        );
        self::assertCount(2, $this->joinLeftCalls);
        [$claimJoinTable, $claimJoinCondition, $claimJoinColumns] = $this->joinLeftCalls[1];
        self::assertSame(['cl' => 'ordo_customer_inactive_trigger_claim'], $claimJoinTable);
        self::assertSame("cl.customer_id = c.entity_id AND cl.campaign_id = '5'", $claimJoinCondition);
        self::assertSame(['last_fired_at'], array_keys($claimJoinColumns));
        self::assertSame('MAX(cl.fired_at)', (string) $claimJoinColumns['last_fired_at']);
        self::assertSame(
            ['last_fired_at IS NULL OR last_fired_at < COALESCE(last_order_at, registered_at)', null],
            $this->havingCalls[1]
        );
    }
}
