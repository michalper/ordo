<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Cron;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Ordo\Automation\Api\Data\CampaignTriggerInterface;
use Ordo\Automation\Cron\SendLoyaltyPointsExpiringReminders;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\CampaignDispatcher;
use Ordo\Automation\Model\Cron\CustomerStoreFilter;
use Ordo\Automation\Model\Cron\ReminderLogStore;
use Ordo\Automation\Model\Queue\CampaignDispatchPublisher;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class SendLoyaltyPointsExpiringRemindersTest extends TestCase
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

    private function makeConnection(array $rows, int $alreadyLoggedCount = 0): AdapterInterface
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->method('quoteIdentifier')->willReturnCallback(fn (string $s) => "`{$s}`");
        $connection->method('quoteInto')->willReturnCallback(
            fn (string $text, $value) => str_replace('?', "'{$value}'", $text)
        );
        $connection->method('fetchAll')->willReturn($rows);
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

    public function testExecuteSkipsWhenLoyaltyPointsDisabled(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isLoyaltyPointsEnabled')->willReturn(false);
        $config->method('getLoyaltyPointsExpiryDays')->willReturn(30);
        $config->method('getLoyaltyPointsExpiryWarningDays')->willReturn(5);

        $resourceConnection = $this->createMock(ResourceConnection::class);
        $resourceConnection->expects(self::never())->method('getConnection');

        $this->makeCron($config, $resourceConnection)->execute();
    }

    public function testExecuteSkipsWhenExpiryDaysIsZero(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isLoyaltyPointsEnabled')->willReturn(true);
        $config->method('getLoyaltyPointsExpiryDays')->willReturn(0);
        $config->method('getLoyaltyPointsExpiryWarningDays')->willReturn(5);

        $resourceConnection = $this->createMock(ResourceConnection::class);
        $resourceConnection->expects(self::never())->method('getConnection');

        $this->makeCron($config, $resourceConnection)->execute();
    }

    public function testExecuteSkipsWhenWarningDaysIsZero(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isLoyaltyPointsEnabled')->willReturn(true);
        $config->method('getLoyaltyPointsExpiryDays')->willReturn(30);
        $config->method('getLoyaltyPointsExpiryWarningDays')->willReturn(0);

        $resourceConnection = $this->createMock(ResourceConnection::class);
        $resourceConnection->expects(self::never())->method('getConnection');

        $this->makeCron($config, $resourceConnection)->execute();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteQueuesTriggerForDueLedgerRow(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isLoyaltyPointsEnabled')->willReturn(true);
        $config->method('getLoyaltyPointsExpiryDays')->willReturn(30);
        $config->method('getLoyaltyPointsExpiryWarningDays')->willReturn(5);

        $connection = $this->makeConnection([
            ['ledger_id' => 42, 'customer_id' => 5, 'points_delta' => 150],
        ]);
        $connection->expects(self::once())->method('insert');

        $resourceConnection = $this->makeResourceConnection($connection);

        $publisher = $this->createMock(CampaignDispatchPublisher::class);
        $publisher->expects(self::once())->method('publishMany')
            ->with(CampaignTriggerInterface::TRIGGER_LOYALTY_POINTS_EXPIRING, [
                ['customer_id' => 5, 'at_risk_points' => 150],
            ]);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')
            ->with(self::stringContains('1 loyalty points expiring triggers'));

        $this->makeCron($config, $resourceConnection, $publisher, $logger)->execute();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteLogsErrorAndRollsBackClaimWhenPublishingThrows(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isLoyaltyPointsEnabled')->willReturn(true);
        $config->method('getLoyaltyPointsExpiryDays')->willReturn(30);
        $config->method('getLoyaltyPointsExpiryWarningDays')->willReturn(5);

        $connection = $this->makeConnection([
            ['ledger_id' => 42, 'customer_id' => 5, 'points_delta' => 150],
        ]);
        $connection->expects(self::once())->method('insert');
        $connection->expects(self::once())->method('delete')
            ->with('ordo_loyalty_points_expiring_reminder_log', ['ledger_id IN (?)' => [42]]);

        $resourceConnection = $this->makeResourceConnection($connection);

        $publisher = $this->createMock(CampaignDispatchPublisher::class);
        $publisher->method('publishMany')->willThrowException(new \RuntimeException('queue down'));

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')
            ->with(self::stringContains('queue 1 loyalty points expiring triggers'));
        $logger->expects(self::once())->method('info')
            ->with(self::stringContains('0 loyalty points expiring triggers'));

        $this->makeCron($config, $resourceConnection, $publisher, $logger)->execute();
    }

    /**
     * Regression: a plain insert-then-dispatch let two overlapping runs (both selecting the same
     * due ledger rows before either logged) dispatch the same row twice - the claim's atomic
     * re-check must make the losing run skip instead of inserting a second log row.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteDoesNotQueueWhenLedgerRowWasAlreadyClaimed(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isLoyaltyPointsEnabled')->willReturn(true);
        $config->method('getLoyaltyPointsExpiryDays')->willReturn(30);
        $config->method('getLoyaltyPointsExpiryWarningDays')->willReturn(5);

        $connection = $this->makeConnection(
            [['ledger_id' => 42, 'customer_id' => 5, 'points_delta' => 150]],
            alreadyLoggedCount: 1
        );
        $connection->expects(self::never())->method('insert');

        $resourceConnection = $this->makeResourceConnection($connection);

        $publisher = $this->createMock(CampaignDispatchPublisher::class);
        $publisher->expects(self::never())->method('publishMany');

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')
            ->with(self::stringContains('0 loyalty points expiring triggers'));

        $this->makeCron($config, $resourceConnection, $publisher, $logger)->execute();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteQueuesNothingWhenNoRowsFound(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isLoyaltyPointsEnabled')->willReturn(true);
        $config->method('getLoyaltyPointsExpiryDays')->willReturn(30);
        $config->method('getLoyaltyPointsExpiryWarningDays')->willReturn(5);

        $connection = $this->makeConnection([]);
        $connection->expects(self::never())->method('insert');

        $resourceConnection = $this->makeResourceConnection($connection);

        $publisher = $this->createMock(CampaignDispatchPublisher::class);
        $publisher->expects(self::never())->method('publishMany');

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')
            ->with(self::stringContains('0 loyalty points expiring triggers'));

        $this->makeCron($config, $resourceConnection, $publisher, $logger)->execute();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteClaimsAndQueuesInBatches(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isLoyaltyPointsEnabled')->willReturn(true);
        $config->method('getLoyaltyPointsExpiryDays')->willReturn(30);
        $config->method('getLoyaltyPointsExpiryWarningDays')->willReturn(5);

        $rows = [];
        for ($id = 1; $id <= 501; $id++) {
            $rows[] = ['ledger_id' => $id, 'customer_id' => $id, 'points_delta' => 10];
        }
        $sizes = [];
        $publisher = $this->createStub(CampaignDispatchPublisher::class);
        $publisher->method('publishMany')->willReturnCallback(
            function (string $trigger, array $contexts) use (&$sizes): void {
                $sizes[] = count($contexts);
            }
        );
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')
            ->with(self::stringContains('queued 501 loyalty points expiring triggers'));

        $this->makeCron($config, $this->makeResourceConnection($this->makeConnection($rows)), $publisher, $logger)
            ->execute();

        self::assertSame([500, 1], $sizes);
    }

    public function testExecuteReadsNothingWhenNoCampaignListens(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isLoyaltyPointsEnabled')->willReturn(true);
        $config->method('getLoyaltyPointsExpiryDays')->willReturn(30);
        $config->method('getLoyaltyPointsExpiryWarningDays')->willReturn(5);

        $resourceConnection = $this->createMock(ResourceConnection::class);
        $resourceConnection->expects(self::never())->method('getConnection');

        $this->makeCron($config, $resourceConnection, hasCampaign: false)->execute();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testEachStoreViewFollowsItsOwnSettings(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isLoyaltyPointsEnabled')->willReturnMap([[1, false], [2, true], [3, true], [4, true]]);
        $config->method('getLoyaltyPointsExpiryDays')->willReturnMap([[1, 30], [2, 30], [3, 60], [4, 30]]);
        $config->method('getLoyaltyPointsExpiryWarningDays')->willReturn(5);

        $filters = [];
        $filter = $this->createStub(CustomerStoreFilter::class);
        $filter->method('apply')->willReturnCallback(
            function (Select $select, string $column, ?array $storeIds) use (&$filters): void {
                $filters[] = [$column, $storeIds];
            }
        );

        $this->makeCron(
            $config,
            $this->makeResourceConnection($this->makeConnection([])),
            storeIds: [1, 2, 3, 4],
            customerStoreFilter: $filter
        )->execute();

        self::assertSame([['l.customer_id', [2, 4]], ['l.customer_id', [3]]], $filters);
    }

    /**
     * @param list<int> $storeIds
     */
    private function makeCron(
        Config $config,
        ResourceConnection $resourceConnection,
        ?CampaignDispatchPublisher $publisher = null,
        ?LoggerInterface $logger = null,
        bool $hasCampaign = true,
        array $storeIds = [1],
        ?CustomerStoreFilter $customerStoreFilter = null
    ): SendLoyaltyPointsExpiringReminders {
        $dispatcher = $this->createStub(CampaignDispatcher::class);
        $dispatcher->method('hasCampaignsForTrigger')->willReturnCallback(
            static fn (string $trigger): bool => $hasCampaign
                && $trigger === CampaignTriggerInterface::TRIGGER_LOYALTY_POINTS_EXPIRING
        );

        return new SendLoyaltyPointsExpiringReminders(
            $config,
            $resourceConnection,
            $dispatcher,
            $this->makeCronRunLogger($logger ?? $this->createStub(LoggerInterface::class)),
            new ReminderLogStore($resourceConnection),
            $publisher ?? $this->createStub(CampaignDispatchPublisher::class),
            $this->makeStoreSettingGroups(...$storeIds),
            $customerStoreFilter ?? $this->createStub(CustomerStoreFilter::class)
        );
    }
}
