<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Cron;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Framework\DB\Select;
use Ordo\Automation\Api\Data\CampaignTriggerInterface;
use Ordo\Automation\Cron\DispatchCustomerAnniversaryCampaigns;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\CampaignDispatcher;
use Ordo\Automation\Model\CampaignTrigger;
use Ordo\Automation\Model\Cron\ReminderLogStore;
use Ordo\Automation\Model\Cron\RunTimeBudget;
use Ordo\Automation\Model\ResourceModel\Campaign\Trigger\Collection as TriggerCollection;
use Ordo\Automation\Model\ResourceModel\Campaign\Trigger\CollectionFactory as TriggerCollectionFactory;
use Psr\Log\LoggerInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

class DispatchCustomerAnniversaryCampaignsTest extends TestCase
{
    use MakesCronRunLoggerTrait;
    use MakesStoreSettingGroupsTrait;

    /** @var array<int, array{string, mixed}> every Select::where() call, in order */
    private array $whereCalls = [];

    private function makeSelect(): Select
    {
        $select = $this->createStub(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('where')->willReturnCallback(function (string $condition, $value = null) use (&$select) {
            $this->whereCalls[] = [$condition, $value];

            return $select;
        });
        $select->method('group')->willReturnSelf();
        $select->method('assemble')->willReturn('');

        return $select;
    }

    /**
     * @param int[] $matchingCustomerIds
     */
    private function makeConnection(array $matchingCustomerIds, int $alreadyFiredCount = 0): AdapterInterface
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
            function () use (&$fetchColCalls, $matchingCustomerIds): array {
                return $fetchColCalls++ % 2 === 0 ? $matchingCustomerIds : [];
            }
        );
        // ReminderLogStore::claim(): the GET_LOCK acquisition succeeds, and its re-check counts
        // $alreadyFiredCount matching claim rows (0 = free to claim/not yet fired this year).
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
        ?LoggerInterface $logger = null,
        string $localTime = 'now'
    ): DispatchCustomerAnniversaryCampaigns {
        $timezone = $this->createStub(TimezoneInterface::class);
        $timezone->method('date')->willReturn(new \DateTime($localTime));

        return new DispatchCustomerAnniversaryCampaigns(
            $config,
            $resourceConnection,
            $triggerCollectionFactory,
            $dispatcher ?? $this->createStub(CampaignDispatcher::class),
            new ReminderLogStore($resourceConnection),
            $this->makeCronRunLogger($logger ?? $this->createStub(LoggerInterface::class)),
            new RunTimeBudget($this->createStub(DateTime::class)),
            $this->makeStoreSettingGroups(),
            $this->makeCustomerStoreFilter(),
            $timezone
        );
    }

    /**
     * @return array<string, array{string, int[]}>
     */
    public static function anniversaryDaysCases(): array
    {
        return [
            'an ordinary day' => ['2027-06-15', [15]],
            'Feb 28 of a non-leap year also covers Feb 29' => ['2027-02-28', [28, 29]],
            'Feb 28 of a leap year does not (Feb 29 comes tomorrow)' => ['2028-02-28', [28]],
            'Feb 29 of a leap year' => ['2028-02-29', [29]],
            'the 28th of another month' => ['2027-03-28', [28]],
        ];
    }

    /**
     * @param int[] $expected
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('anniversaryDaysCases')]
    public function testAnniversaryDaysFor(string $today, array $expected): void
    {
        $cron = $this->makeCron(
            $this->createStub(Config::class),
            $this->createStub(ResourceConnection::class),
            $this->createStub(TriggerCollectionFactory::class)
        );

        self::assertSame($expected, $cron->anniversaryDaysFor(new \DateTimeImmutable($today)));
    }

    public function testExecuteSkipsEntirelyWhenDisabled(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isCustomerAnniversaryTriggerEnabled')->willReturn(false);

        $triggerCollectionFactory = $this->createMock(TriggerCollectionFactory::class);
        $triggerCollectionFactory->expects(self::never())->method('create');

        $this->makeCron(
            $config,
            $this->createStub(ResourceConnection::class),
            $triggerCollectionFactory
        )->execute();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteDispatchesScheduledTriggerForEachMatchingCustomer(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isCustomerAnniversaryTriggerEnabled')->willReturn(true);

        $trigger = $this->makeTrigger(1, 5, '{"date_source": "dob"}');
        $triggerCollectionFactory = $this->createMock(TriggerCollectionFactory::class);
        $triggerCollectionFactory->method('create')->willReturn($this->makeTriggerCollection([$trigger]));

        $connection = $this->makeConnection([42]);
        $connection->expects(self::once())->method('insert');

        $dispatcher = $this->createMock(CampaignDispatcher::class);
        $dispatcher->expects(self::once())->method('dispatchScheduledTrigger')
            ->with(5, [
                'customer_id' => 42,
                'trigger_event' => CampaignTriggerInterface::TRIGGER_CUSTOMER_ANNIVERSARY,
            ]);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')->with(self::stringContains('1 customer_anniversary'));

        $this->makeCron(
            $config,
            $this->makeResourceConnection($connection),
            $triggerCollectionFactory,
            $dispatcher,
            $logger
        )->execute();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteDispatchesScheduledTriggerForFirstOrderDateSource(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isCustomerAnniversaryTriggerEnabled')->willReturn(true);

        $trigger = $this->makeTrigger(1, 5, '{"date_source": "first_order"}');
        $triggerCollectionFactory = $this->createMock(TriggerCollectionFactory::class);
        $triggerCollectionFactory->method('create')->willReturn($this->makeTriggerCollection([$trigger]));

        $connection = $this->makeConnection([42]);
        $connection->expects(self::once())->method('insert');

        $dispatcher = $this->createMock(CampaignDispatcher::class);
        $dispatcher->expects(self::once())->method('dispatchScheduledTrigger')
            ->with(5, [
                'customer_id' => 42,
                'trigger_event' => CampaignTriggerInterface::TRIGGER_CUSTOMER_ANNIVERSARY,
            ]);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')->with(self::stringContains('1 customer_anniversary'));

        $this->makeCron(
            $config,
            $this->makeResourceConnection($connection),
            $triggerCollectionFactory,
            $dispatcher,
            $logger
        )->execute();
    }

    /**
     * A trigger with no (or an unrecognized) date_source param must never scan or dispatch at
     * all - a misconfigured/incomplete campaign save should fail closed, not guess a source.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteSkipsATriggerWithNoDateSourceParam(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isCustomerAnniversaryTriggerEnabled')->willReturn(true);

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
     * Already fired for this (customer, campaign) pair this calendar year - must not dispatch
     * again until next year.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteDoesNotRefireForTheSameCalendarYear(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isCustomerAnniversaryTriggerEnabled')->willReturn(true);

        $trigger = $this->makeTrigger(1, 5, '{"date_source": "registration"}');
        $triggerCollectionFactory = $this->createMock(TriggerCollectionFactory::class);
        $triggerCollectionFactory->method('create')->willReturn($this->makeTriggerCollection([$trigger]));

        $connection = $this->makeConnection([42], alreadyFiredCount: 1);
        $connection->expects(self::never())->method('insert');

        $dispatcher = $this->createMock(CampaignDispatcher::class);
        $dispatcher->expects(self::never())->method('dispatchScheduledTrigger');

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')->with(self::stringContains('0 customer_anniversary'));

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
        $config->method('isCustomerAnniversaryTriggerEnabled')->willReturn(true);

        $trigger = $this->makeTrigger(1, 5, '{"date_source": "dob"}');
        $triggerCollectionFactory = $this->createMock(TriggerCollectionFactory::class);
        $triggerCollectionFactory->method('create')->willReturn($this->makeTriggerCollection([$trigger]));

        $connection = $this->makeConnection([42]);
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
            $dispatcher,
            $logger
        )->execute();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteContinuesOtherTriggersWhenOneThrowsWhileScanning(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isCustomerAnniversaryTriggerEnabled')->willReturn(true);

        $brokenTrigger = $this->createStub(CampaignTrigger::class);
        $brokenTrigger->method('getEntityId')->willReturn(1);
        $brokenTrigger->method('getCampaignId')->willReturn(5);
        $brokenTrigger->method('getParams')->willThrowException(new \RuntimeException('corrupt params'));

        $goodTrigger = $this->makeTrigger(2, 6, '{"date_source": "dob"}');

        $triggerCollectionFactory = $this->createMock(TriggerCollectionFactory::class);
        $triggerCollectionFactory->method('create')->willReturn(
            $this->makeTriggerCollection([$brokenTrigger, $goodTrigger])
        );

        $connection = $this->makeConnection([42]);

        $dispatcher = $this->createMock(CampaignDispatcher::class);
        $dispatcher->expects(self::once())->method('dispatchScheduledTrigger')->with(6, self::isArray());

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error');
        $logger->expects(self::once())->method('info')->with(self::stringContains('1 customer_anniversary'));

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
     * campaign, same calendar year - otherwise it would skip customers claim() itself would let
     * through.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteLooksUpExistingClaimsForThisYearOnly(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isCustomerAnniversaryTriggerEnabled')->willReturn(true);

        $trigger = $this->makeTrigger(1, 5, '{"date_source": "dob"}');
        $triggerCollectionFactory = $this->createMock(TriggerCollectionFactory::class);
        $triggerCollectionFactory->method('create')->willReturn($this->makeTriggerCollection([$trigger]));

        $year = 2031;
        $connection = $this->makeConnection([42]);
        $connection->expects(self::once())->method('insert')->with(
            'ordo_customer_anniversary_trigger_claim',
            // identicalTo: fired_year is written as an int, not the '2026' string format() returns.
            self::identicalTo(['customer_id' => 42, 'campaign_id' => 5, 'fired_year' => $year])
        );

        // The shop's own New Year, whatever the server's clock says.
        $this->makeCron(
            $config,
            $this->makeResourceConnection($connection),
            $triggerCollectionFactory,
            localTime: '2031-01-01 05:00:00'
        )->execute();

        self::assertContains(['`customer_id` IN (?)', [42]], $this->whereCalls);
        self::assertContains(['campaign_id = ?', 5], $this->whereCalls);
        self::assertContains(['fired_year = ?', $year], $this->whereCalls);
    }
}
