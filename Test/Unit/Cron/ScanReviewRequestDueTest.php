<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Cron;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Ordo\Automation\Api\Data\CampaignTriggerInterface;
use Ordo\Automation\Cron\ScanReviewRequestDue;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\CampaignDispatcher;
use Ordo\Automation\Model\Cron\ReminderLogStore;
use Ordo\Automation\Model\Cron\RunTimeBudget;
use Psr\Log\LoggerInterface;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;

class ScanReviewRequestDueTest extends TestCase
{
    use MakesCronRunLoggerTrait;
    use MakesStoreSettingGroupsTrait;

    private function makeSelect(): Select
    {
        $select = $this->createStub(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('joinLeft')->willReturnSelf();
        $select->method('where')->willReturnSelf();

        return $select;
    }

    private function makeConnection(
        array $rows,
        int $alreadyLoggedCount = 0,
        ?Select $select = null
    ): AdapterInterface {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($select ?? $this->makeSelect());
        $connection->method('quoteIdentifier')->willReturnCallback(fn (string $s) => "`{$s}`");
        $connection->method('quoteInto')->willReturnCallback(
            fn (string $text, $value) => str_replace('?', "'{$value}'", $text)
        );
        $connection->method('fetchAll')->willReturn($rows);
        // ReminderLogStore::claim(): the GET_LOCK acquisition succeeds, and its re-check counts
        // $alreadyLoggedCount matching log rows (0 = free to claim).
        $connection->method('fetchOne')->willReturnCallback(
            fn ($query) => is_string($query) && str_contains($query, 'GET_LOCK') ? 1 : $alreadyLoggedCount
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

    public function testExecuteSkipsWhenDisabled(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isReviewRequestEnabled')->willReturn(false);

        $resourceConnection = $this->createMock(ResourceConnection::class);
        $resourceConnection->expects(self::never())->method('getConnection');

        $this->makeCron($config, $resourceConnection)->execute();
    }

    /**
     * No campaign uses the trigger: no order is read or claimed, so a campaign added later still
     * gets every order inside the max-age window.
     */
    public function testExecuteDoesNothingWhenNoCampaignListens(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isReviewRequestEnabled')->willReturn(true);

        $resourceConnection = $this->createMock(ResourceConnection::class);
        $resourceConnection->expects(self::never())->method('getConnection');

        $dispatcher = $this->createMock(CampaignDispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');

        $this->makeCron($config, $resourceConnection, $dispatcher, hasListeners: false)->execute();
    }

    /**
     * The budget is checked before every order: once it runs out the rest is left unclaimed for
     * the next run, and the summary says so.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteStopsWhenOutOfTimeAndLeavesTheRestForTheNextRun(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isReviewRequestEnabled')->willReturn(true);
        $config->method('getReviewRequestDelayDays')->willReturn(14);

        $connection = $this->makeConnection([
            ['order_id' => 41, 'customer_id' => 5],
            ['order_id' => 42, 'customer_id' => 6],
            ['order_id' => 43, 'customer_id' => 7],
            ['order_id' => 44, 'customer_id' => 8],
        ]);
        $connection->expects(self::exactly(2))->method('insert');

        $budget = $this->createMock(RunTimeBudget::class);
        $budget->expects(self::once())->method('deadline')->with(240)->willReturn(1000);
        $budget->expects(self::exactly(3))->method('isPast')->with(1000)
            ->willReturnOnConsecutiveCalls(false, false, true);

        $dispatched = [];
        $dispatcher = $this->createMock(CampaignDispatcher::class);
        $dispatcher->method('dispatch')->willReturnCallback(
            static function (string $trigger, array $context) use (&$dispatched): void {
                $dispatched[] = $context['order_id'];
            }
        );

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')
            ->with('Ordo_Automation: dispatched 2 review request triggers, continuing next run.');

        $this->makeCron($config, $this->makeResourceConnection($connection), $dispatcher, $logger, $budget)->execute();

        self::assertSame([41, 42], $dispatched);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteDispatchesTriggerForDueOrder(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isReviewRequestEnabled')->willReturn(true);
        $config->method('getReviewRequestDelayDays')->willReturn(14);

        $connection = $this->makeConnection([
            ['order_id' => 42, 'customer_id' => 5],
        ]);
        $connection->expects(self::once())->method('insert');

        $resourceConnection = $this->makeResourceConnection($connection);

        $dispatcher = $this->createMock(CampaignDispatcher::class);
        $dispatcher->expects(self::once())->method('dispatch')
            ->with(CampaignTriggerInterface::TRIGGER_REVIEW_REQUEST_DUE, [
                'customer_id' => 5,
                'order_id' => 42,
            ]);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')->with('Ordo_Automation: dispatched 1 review request triggers.');

        $this->makeCron($config, $resourceConnection, $dispatcher, $logger)->execute();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteLogsErrorAndRollsBackClaimWhenDispatchThrows(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isReviewRequestEnabled')->willReturn(true);
        $config->method('getReviewRequestDelayDays')->willReturn(14);

        $connection = $this->makeConnection([
            ['order_id' => 42, 'customer_id' => 5],
        ]);
        $connection->expects(self::once())->method('insert');
        $connection->expects(self::once())->method('delete');

        $resourceConnection = $this->makeResourceConnection($connection);

        $dispatcher = $this->createMock(CampaignDispatcher::class);
        $dispatcher->method('dispatch')->willThrowException(new \RuntimeException('dispatch failed'));

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error');

        $this->makeCron($config, $resourceConnection, $dispatcher, $logger)->execute();
    }

    /**
     * Regression: a plain insert-then-dispatch let two overlapping runs (both selecting the same
     * due orders before either logged) dispatch the same order twice - the claim's atomic
     * re-check must make the losing run skip instead of inserting a second log row.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteDoesNotDispatchWhenOrderWasAlreadyClaimed(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isReviewRequestEnabled')->willReturn(true);
        $config->method('getReviewRequestDelayDays')->willReturn(14);

        $connection = $this->makeConnection(
            [['order_id' => 42, 'customer_id' => 5]],
            alreadyLoggedCount: 1
        );
        $connection->expects(self::never())->method('insert');

        $resourceConnection = $this->makeResourceConnection($connection);

        $dispatcher = $this->createMock(CampaignDispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')->with(self::stringContains('0 review request triggers'));

        $this->makeCron($config, $resourceConnection, $dispatcher, $logger)->execute();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteDispatchesNothingWhenNoRowsFound(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isReviewRequestEnabled')->willReturn(true);
        $config->method('getReviewRequestDelayDays')->willReturn(14);

        $connection = $this->makeConnection([]);
        $connection->expects(self::never())->method('insert');

        $resourceConnection = $this->makeResourceConnection($connection);

        $dispatcher = $this->createMock(CampaignDispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')->with(self::stringContains('0 review request triggers'));

        $this->makeCron($config, $resourceConnection, $dispatcher, $logger)->execute();
    }

    /**
     * Orders that became due more than max_age_days ago are left out - so enabling the feature on
     * a store with years of history doesn't contact every customer who ever ordered. 0 = no limit.
     *
     * @return array<string, array{int, int|null}> max age days, expected days back (null = no limit)
     */
    public static function maxAgeProvider(): array
    {
        return [
            'default 30 days on top of a 14-day delay' => [30, 44],
            'no limit' => [0, null],
        ];
    }

    #[DataProvider('maxAgeProvider')]
    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteLeavesOutOrdersThatBecameDueLongerAgoThanTheMaxAge(int $maxAgeDays, ?int $daysBack): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isReviewRequestEnabled')->willReturn(true);
        $config->method('getReviewRequestDelayDays')->willReturn(14);
        $config->method('getReviewRequestMaxAgeDays')->willReturn($maxAgeDays);

        $whereCalls = [];
        $select = $this->createStub(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('joinLeft')->willReturnSelf();
        $select->method('where')->willReturnCallback(
            function (string $condition, mixed $value = null) use ($select, &$whereCalls) {
                $whereCalls[$condition] = $value;
                return $select;
            }
        );

        $resourceConnection = $this->makeResourceConnection($this->makeConnection([], select: $select));
        $this->makeCron($config, $resourceConnection)->execute();

        if ($daysBack === null) {
            self::assertArrayNotHasKey('o.created_at >= ?', $whereCalls);
            return;
        }

        self::assertArrayHasKey('o.created_at >= ?', $whereCalls);
        $expected = strtotime("-{$daysBack} days");
        self::assertEqualsWithDelta($expected, strtotime((string) $whereCalls['o.created_at >= ?']), 60);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testEachStoreViewFollowsItsOwnSettings(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isReviewRequestEnabled')->willReturnCallback(static fn (?int $id): bool => $id !== 1);
        $config->method('getReviewRequestDelayDays')->willReturnCallback(static fn (?int $id): int => $id === 3 ? 20 : 5);

        $calls = [];
        $select = $this->createStub(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('joinLeft')->willReturnSelf();
        $select->method('where')->willReturnCallback(
            function (string $condition, mixed $value = null) use (&$calls, $select): Select {
                $calls[$condition][] = $value;

                return $select;
            }
        );
        $connection = $this->makeConnection([], select: $select);

        $this->makeCron($config, $this->makeResourceConnection($connection), storeIds: [1, 2, 3, 4])->execute();

        self::assertSame([[2, 4], [3]], $calls['o.store_id IN (?)']);
        self::assertEqualsWithDelta(strtotime('-5 days'), strtotime((string) $calls['o.created_at <= ?'][0]), 60);
        self::assertEqualsWithDelta(strtotime('-20 days'), strtotime((string) $calls['o.created_at <= ?'][1]), 60);
    }

    /**
     * @param CampaignDispatcher|null $dispatcher a campaign listens for review_request_due unless
     *   the test configured hasCampaignsForTrigger() itself
     * @param list<int> $storeIds
     */
    private function makeCron(
        Config $config,
        ResourceConnection $resourceConnection,
        ?CampaignDispatcher $dispatcher = null,
        ?LoggerInterface $logger = null,
        ?RunTimeBudget $runTimeBudget = null,
        bool $hasListeners = true,
        array $storeIds = [1]
    ): ScanReviewRequestDue {
        $dispatcher ??= $this->createStub(CampaignDispatcher::class);
        $dispatcher->method('hasCampaignsForTrigger')->willReturnCallback(
            static fn (string $trigger): bool => $hasListeners
                && $trigger === CampaignTriggerInterface::TRIGGER_REVIEW_REQUEST_DUE
        );

        if ($runTimeBudget === null) {
            $runTimeBudget = $this->createStub(RunTimeBudget::class);
            $runTimeBudget->method('isPast')->willReturn(false);
        }

        return new ScanReviewRequestDue(
            $config,
            $resourceConnection,
            $dispatcher,
            $this->makeCronRunLogger($logger ?? $this->createStub(LoggerInterface::class)),
            new ReminderLogStore($resourceConnection),
            $runTimeBudget,
            $this->makeStoreSettingGroups(...$storeIds)
        );
    }
}
