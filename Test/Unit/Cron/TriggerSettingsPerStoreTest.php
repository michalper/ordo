<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Cron;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Ordo\Automation\Cron\DispatchCustomerInactiveCampaigns;
use Ordo\Automation\Cron\ScanBackInStockAlerts;
use Ordo\Automation\Cron\TagChurnRiskCustomers;
use Ordo\Automation\Cron\TagLoyaltyMilestones;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\CampaignTrigger;
use Ordo\Automation\Model\ChurnRisk\ChurnRiskCalculator;
use Ordo\Automation\Model\Cron\CustomerStoreFilter;
use Ordo\Automation\Model\Cron\ReminderLogStore;
use Ordo\Automation\Model\Cron\StoreTagSync;
use Ordo\Automation\Model\CustomerScoreManager;
use Ordo\Automation\Model\CustomerTagManager;
use Ordo\Automation\Model\LoyaltyTierCalculator;
use Ordo\Automation\Model\ResourceModel\Campaign\Trigger\Collection as TriggerCollection;
use Ordo\Automation\Model\ResourceModel\Campaign\Trigger\CollectionFactory as TriggerCollectionFactory;
use Ordo\Automation\Model\Rfm\RfmCalculator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Store view 1 has the feature off, 2 and 3 have it on. Customers 20-29 belong to store view 2,
 * customers 30-39 to store view 3.
 */
class TriggerSettingsPerStoreTest extends TestCase
{
    use BuildsWithStubsTrait;
    use MakesStoreSettingGroupsTrait;

    public function testChurnRiskTag(): void
    {
        $config = $this->config('isChurnRiskDigestEnabled');
        $config->method('getChurnRiskAtRiskRatio')->willReturnCallback(
            static fn (?int $storeId): float => $storeId === 2 ? 0.5 : 0.9
        );
        $calculator = $this->createStub(ChurnRiskCalculator::class);
        $calculator->method('getChurnRiskRatiosForAllCustomers')->willReturn([10 => 1.0, 20 => 0.7, 30 => 0.7]);
        $tagManager = $this->createMock(CustomerTagManager::class);
        $tagManager->method('getCustomerIdsWithTag')->willReturn([11]);
        $tagManager->expects(self::once())->method('syncTagForSet')
            ->with([20, 11], TagChurnRiskCustomers::TAG_CHURN_RISK)
            ->willReturn(['tagged' => 1, 'untagged' => []]);

        $this->buildWithStubs(TagChurnRiskCustomers::class, [
            'config' => $config,
            'churnRiskCalculator' => $calculator,
            'storeTagSync' => new StoreTagSync($tagManager, $this->customerStoreFilter()),
            'storeSettingGroups' => $this->makeStoreSettingGroups(1, 2, 3),
        ])->execute();
    }

    public function testLoyaltyMilestones(): void
    {
        $rfmCalculator = $this->createStub(RfmCalculator::class);
        $rfmCalculator->method('getAggregatesForAllCustomers')->willReturn([
            10 => ['frequency' => 1],
            20 => ['frequency' => 1],
        ]);
        $scoreManager = $this->createStub(CustomerScoreManager::class);
        $scoreManager->method('getCustomerIdsWithScoreAtLeast')->willReturn([11, 30]);
        $tierCalculator = $this->createStub(LoyaltyTierCalculator::class);
        $tierCalculator->method('getMinimumScoreForTier')->willReturn(50);
        $tagged = [];
        $tagManager = $this->createStub(CustomerTagManager::class);
        $tagManager->method('addTagToCustomers')->willReturnCallback(
            static function (array $customerIds) use (&$tagged): int {
                $tagged[] = $customerIds;

                return count($customerIds);
            }
        );

        $this->buildWithStubs(TagLoyaltyMilestones::class, [
            'config' => $this->config('isLoyaltyMilestonesEnabled'),
            'rfmCalculator' => $rfmCalculator,
            'customerScoreManager' => $scoreManager,
            'loyaltyTierCalculator' => $tierCalculator,
            'customerTagManager' => $tagManager,
            'storeSettingGroups' => $this->makeStoreSettingGroups(1, 2, 3),
            'customerStoreFilter' => $this->customerStoreFilter(),
        ])->execute();

        self::assertSame([[20], [30], [30]], $tagged);
    }

    public function testInactiveTriggerUsesTheCooldownOfEachStoreView(): void
    {
        $config = $this->config('isCustomerInactiveTriggerEnabled');
        $config->method('getCustomerInactiveRefireCooldownDays')->willReturnCallback(
            static fn (?int $storeId): int => $storeId === 2 ? 60 : 30
        );
        $trigger = $this->createStub(CampaignTrigger::class);
        $trigger->method('getParams')->willReturn(['days' => '90']);
        $trigger->method('getCampaignId')->willReturn(5);
        $triggers = $this->createStub(TriggerCollection::class);
        $triggers->method('getIterator')->willReturn(new \ArrayIterator([$trigger]));
        $triggerFactory = $this->createStub(TriggerCollectionFactory::class);
        $triggerFactory->method('create')->willReturn($triggers);

        $calls = [];
        $connection = $this->connection($calls);
        $connection->method('fetchCol')->willReturnOnConsecutiveCalls(['20'], ['30']);
        $checked = [];
        $claimDays = null;
        $logStore = $this->createStub(ReminderLogStore::class);
        $logStore->method('fetchExistingIds')->willReturnCallback(
            function (string $table, string $column, array $ids, array $match) use (&$checked, &$claimDays): array {
                $checked = $ids;
                $claimDays = $this->daysAgo($match['fired_at >= ?']);

                return array_fill_keys($ids, true);
            }
        );

        $this->buildWithStubs(DispatchCustomerInactiveCampaigns::class, [
            'config' => $config,
            'resourceConnection' => $this->resourceConnection($connection),
            'campaignTriggerCollectionFactory' => $triggerFactory,
            'reminderLogStore' => $logStore,
            'storeSettingGroups' => $this->makeStoreSettingGroups(1, 2, 3),
            'customerStoreFilter' => $this->makeCustomerStoreFilter(),
        ])->execute();

        $cooldowns = [];
        $stores = [];
        foreach ($calls as [$condition, $value]) {
            if ($condition === 'last_fired_at IS NULL OR last_fired_at < ?') {
                $cooldowns[] = $this->daysAgo($value);
            }
            if ($condition === 'c.entity_id of a customer of store') {
                $stores[] = $value;
            }
        }
        self::assertSame([60, 30], $cooldowns);
        self::assertSame([[2], [3]], $stores);
        self::assertSame([20, 30], $checked);
        self::assertSame(30, $claimDays);
    }

    /**
     * @return array<string, array{bool, string}>
     */
    public static function guestCases(): array
    {
        return [
            'on in the default store' => [
                true,
                '(customer_id IS NULL AND (store_id IN (2, 3) OR store_id IS NULL)) OR customer_id IN (2, 3)',
            ],
            'off in the default store' => [
                false,
                '(customer_id IS NULL AND (store_id IN (2, 3))) OR customer_id IN (2, 3)',
            ],
        ];
    }

    #[DataProvider('guestCases')]
    public function testPriceWatch(bool $onByDefault, string $expected): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isPriceWatchEnabled')->willReturnCallback(
            static fn (?int $storeId = null): bool => $storeId === null ? $onByDefault : $storeId !== 1
        );
        $config->method('getPriceWatchScanBatchSize')->willReturn(10);
        $calls = [];
        $connection = $this->connection($calls);
        $connection->method('fetchAll')->willReturn([]);

        $this->buildWithStubs(ScanBackInStockAlerts::class, [
            'config' => $config,
            'resourceConnection' => $this->resourceConnection($connection),
            'storeSettingGroups' => $this->makeStoreSettingGroups(1, 2, 3),
            'customerStoreFilter' => $this->customerStoreFilter(),
        ])->execute();

        self::assertContains([$expected, null], $calls);
    }

    private function config(string $enabledMethod): Config
    {
        $config = $this->createStub(Config::class);
        $config->method($enabledMethod)->willReturnCallback(static fn (?int $storeId): bool => $storeId !== 1);

        return $config;
    }

    private function customerStoreFilter(): CustomerStoreFilter
    {
        $filter = $this->createStub(CustomerStoreFilter::class);
        $filter->method('keep')->willReturnCallback(
            static fn (array $customerIds, ?array $storeIds): array => array_values(array_filter(
                $customerIds,
                static fn (int $id): bool => $storeIds === null || in_array(intdiv($id, 10), $storeIds, true)
            ))
        );
        $filter->method('condition')->willReturnCallback(
            static fn (string $column, array $storeIds): string => $column . ' IN (' . implode(', ', $storeIds) . ')'
        );

        return $filter;
    }

    /**
     * @param list<array{string, mixed}> $calls filled with every where() and having() call
     */
    private function connection(array &$calls): AdapterInterface
    {
        $select = $this->createStub(Select::class);
        foreach (['from', 'joinLeft', 'group', 'order', 'limit'] as $method) {
            $select->method($method)->willReturnSelf();
        }
        foreach (['where', 'having'] as $method) {
            $select->method($method)->willReturnCallback(
                static function (string $condition, mixed $value = null) use ($select, &$calls): Select {
                    $calls[] = [$condition, $value];

                    return $select;
                }
            );
        }
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($select);

        return $connection;
    }

    private function resourceConnection(AdapterInterface $connection): ResourceConnection
    {
        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnArgument(0);

        return $resourceConnection;
    }

    private function daysAgo(mixed $date): int
    {
        return (int) round((time() - (int) strtotime((string) $date)) / 86400);
    }
}
