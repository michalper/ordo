<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Cron;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Ordo\Automation\Cron\SendWinBackEmails;
use Ordo\Automation\Cron\TagInactiveCustomers;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\Cron\StoreTagSync;
use Ordo\Automation\Model\CustomerTagManager;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class TagInactiveCustomersTest extends TestCase
{
    use MakesCronRunLoggerTrait;
    use MakesStoreSettingGroupsTrait;

    private function makeSelect(): Select
    {
        $select = $this->createStub(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('joinLeft')->willReturnSelf();
        $select->method('where')->willReturnSelf();
        $select->method('group')->willReturnSelf();
        $select->method('having')->willReturnSelf();

        return $select;
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteSkipsWhenLifecycleEmailsDisabled(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isLifecycleEmailsEnabled')->willReturn(false);

        $resourceConnection = $this->createMock(ResourceConnection::class);
        $resourceConnection->expects(self::never())->method('getConnection');

        $tagManager = $this->createMock(CustomerTagManager::class);

        (new TagInactiveCustomers($config, $resourceConnection, $tagManager, $this->makeCronRunLogger($this->createStub(LoggerInterface::class)), $this->makeStoreSettingGroups(), new StoreTagSync($tagManager, $this->makeCustomerStoreFilter()), $this->makeCustomerStoreFilter()))->execute();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteTagsNewlyInactiveAndClearsRecovered(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isLifecycleEmailsEnabled')->willReturn(true);
        $config->method('getWinBackInactiveDays')->willReturn(90);

        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->method('fetchCol')->willReturn(['5', '7']);

        $resourceConnection = $this->createMock(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        // The actual tag/untag logic is CustomerTagManager::syncTagForSet()'s own responsibility
        // now (tested directly in CustomerTagManagerTest) - this test only verifies the cron
        // passes it the right qualifying set and also clears the dependent win-back-sent tag for
        // every customer syncTagForSet() just untagged.
        $tagManager = $this->createMock(CustomerTagManager::class);
        $tagManager->expects(self::once())->method('syncTagForSet')
            ->with([5, 7], TagInactiveCustomers::TAG_INACTIVE)
            ->willReturn(['tagged' => 1, 'untagged' => [9]]);
        $tagManager->expects(self::once())->method('removeTag')
            ->with(9, SendWinBackEmails::TAG_WIN_BACK_SENT);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')->with(self::stringContains('tagged 1 customers as inactive, cleared 1'));

        (new TagInactiveCustomers($config, $resourceConnection, $tagManager, $this->makeCronRunLogger($logger), $this->makeStoreSettingGroups(), new StoreTagSync($tagManager, $this->makeCustomerStoreFilter()), $this->makeCustomerStoreFilter()))->execute();
    }

    public function testEachStoreViewUsesItsOwnNumberOfDaysAndOnlyItsCustomers(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isLifecycleEmailsEnabled')->willReturnCallback(static fn (?int $id): bool => $id !== 1);
        $config->method('getWinBackInactiveDays')->willReturnCallback(static fn (?int $id): int => $id === 2 ? 60 : 90);

        $conditions = [];
        $select = $this->createStub(Select::class);
        foreach (['from', 'joinLeft', 'group'] as $method) {
            $select->method($method)->willReturnSelf();
        }
        foreach (['where', 'having'] as $method) {
            $select->method($method)->willReturnCallback(
                static function (string $condition, mixed $value) use (&$conditions, $select): Select {
                    $conditions[] = [$condition, is_string($value) ? substr($value, 0, 10) : $value];

                    return $select;
                }
            );
        }
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->method('fetchCol')->willReturnOnConsecutiveCalls(['5'], ['7']);
        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnArgument(0);

        $tagManager = $this->createMock(CustomerTagManager::class);
        $tagManager->method('getCustomerIdsWithTag')->willReturn([]);
        $tagManager->expects(self::once())->method('syncTagForSet')
            ->with([5, 7], TagInactiveCustomers::TAG_INACTIVE)
            ->willReturn(['tagged' => 2, 'untagged' => []]);

        (new TagInactiveCustomers(
            $config,
            $resourceConnection,
            $tagManager,
            $this->makeCronRunLogger($this->createStub(LoggerInterface::class)),
            $this->makeStoreSettingGroups(1, 2, 3),
            new StoreTagSync($tagManager, $this->makeCustomerStoreFilter()),
            $this->makeCustomerStoreFilter()
        ))->execute();

        $expected = [];
        foreach ([2 => 60, 3 => 90] as $storeId => $days) {
            $cutoff = date('Y-m-d', (int) strtotime("-{$days} days"));
            $expected[] = ['c.created_at <= ?', $cutoff];
            $expected[] = ['last_order_at IS NULL OR last_order_at <= ?', $cutoff];
            $expected[] = ['c.entity_id of a customer of store', [$storeId]];
        }
        self::assertSame($expected, $conditions);
    }
}
