<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Cron;

use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Framework\DB\Select;
use Ordo\Automation\Cron\ExpireOverdueOffers;
use Ordo\Automation\Cron\SendCreditLimitAlerts;
use Ordo\Automation\Cron\SendOfferExpiryReminders;
use Ordo\Automation\Cron\SendReorderReminders;
use Ordo\Automation\Cron\SendWinBackEmails;
use Ordo\Automation\Cron\TagReorderCycleAtRiskCustomers;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\CreditLimitCalculator;
use Ordo\Automation\Model\Cron\CustomerStoreFilter;
use Ordo\Automation\Model\Cron\ReminderEmailSender;
use Ordo\Automation\Model\Cron\ReminderLogStore;
use Ordo\Automation\Model\Cron\StoreTagSync;
use Ordo\Automation\Model\CustomerMapBuilder;
use Ordo\Automation\Model\CustomerStoreResolver;
use Ordo\Automation\Model\WebsiteDefaultStores;
use Ordo\Automation\Model\CustomerTagManager;
use Ordo\Automation\Model\Offer;
use Ordo\Automation\Model\ReorderCycle;
use Ordo\Automation\Model\ReorderCycle\ReorderCycleDriftCalculator;
use Ordo\Automation\Model\ResourceModel\Offer as OfferResource;
use Ordo\Automation\Model\ResourceModel\Offer\Collection as OfferCollection;
use Ordo\Automation\Model\ResourceModel\Offer\CollectionFactory as OfferCollectionFactory;
use Ordo\Automation\Model\ResourceModel\ReorderCycle\Collection as ReorderCycleCollection;
use Ordo\Automation\Model\ResourceModel\ReorderCycle\CollectionFactory as ReorderCycleCollectionFactory;
use PHPUnit\Framework\TestCase;

/**
 * Store view 1 has the feature off; 2 and 3 have it on with different settings. Customer 20 belongs
 * to store view 2 and customer 30 to store view 3.
 */
class ReminderSettingsPerStoreTest extends TestCase
{
    use BuildsWithStubsTrait;
    use MakesStoreSettingGroupsTrait;

    /** @var list<array{string, list<int>|null}> */
    private array $limits = [];

    /** @var list<string> customer emails, in the order they were sent */
    private array $sentTo = [];

    public function testReorderReminders(): void
    {
        $config = $this->config('isReorderReminderEnabled', ['getReorderLeadDays' => [2 => 3, 3 => 10]]);
        $targetDates = [];
        $factory = $this->createStub(ReorderCycleCollectionFactory::class);
        $factory->method('create')->willReturnOnConsecutiveCalls(
            $this->collection(ReorderCycleCollection::class, 'addDueTodayFilter', $targetDates, ReorderCycle::class, 20),
            $this->collection(ReorderCycleCollection::class, 'addDueTodayFilter', $targetDates, ReorderCycle::class, 30)
        );

        $this->runCron(SendReorderReminders::class, $config, ['reorderCycleCollectionFactory' => $factory]);

        self::assertSame([$this->inDays(3), $this->inDays(10)], $targetDates);
        self::assertSame([['main_table.customer_id', [2]], ['main_table.customer_id', [3]]], $this->limits);
        self::assertSame(['20@example.com', '30@example.com'], $this->sentTo);
    }

    public function testOfferReminders(): void
    {
        $config = $this->config('isOfferReminderEnabled', [
            'getOfferLeadDays' => [2 => 3, 3 => 10],
            'getOfferMaxSelfExtensions' => [2 => 1, 3 => 4],
        ]);
        $targetDates = [];
        $maxExtensions = [];
        $factory = $this->createStub(OfferCollectionFactory::class);
        $factory->method('create')->willReturnOnConsecutiveCalls(
            $this->collection(OfferCollection::class, 'addExpiringOnFilter', $targetDates, Offer::class, 20, $maxExtensions),
            $this->collection(OfferCollection::class, 'addExpiringOnFilter', $targetDates, Offer::class, 30, $maxExtensions)
        );

        $this->runCron(SendOfferExpiryReminders::class, $config, ['offerCollectionFactory' => $factory]);

        self::assertSame([$this->inDays(3), $this->inDays(10)], $targetDates);
        self::assertSame([['main_table.customer_id', [2]], ['main_table.customer_id', [3]]], $this->limits);
        self::assertSame(['20@example.com', '30@example.com'], $this->sentTo);
        self::assertSame([1, 4], $maxExtensions);
    }

    public function testOverdueOffersExpireOnlyWhereOffersAreOn(): void
    {
        $offerResource = $this->createMock(OfferResource::class);
        $offerResource->expects(self::once())->method('expireOverdue')->with(date('Y-m-d'), [2, 3])->willReturn(4);

        $this->runCron(ExpireOverdueOffers::class, $this->config('isOfferReminderEnabled'), [
            'offerResource' => $offerResource,
        ]);
    }

    public function testCreditLimitAlerts(): void
    {
        $config = $this->config('isCreditLimitAlertEnabled', [
            'getCreditLimitWarningThreshold' => [2 => 80, 3 => 95],
            'getCreditLimitAlertCooldownDays' => [2 => 7, 3 => 30],
        ]);
        $calculator = $this->createStub(CreditLimitCalculator::class);
        $calculator->method('getCreditLimitsByCustomer')->willReturn(
            [10 => 100.0, 20 => 100.0, 21 => 100.0, 30 => 100.0, 31 => 100.0]
        );
        $calculator->method('getUsedCreditForCustomers')->willReturn(
            [10 => 90.0, 20 => 90.0, 21 => 70.0, 30 => 90.0, 31 => 97.0]
        );
        $claims = [];
        $logStore = $this->createStub(ReminderLogStore::class);
        $logStore->method('claimAndRun')->willReturnCallback(
            function (string $table, array $match) use (&$claims): bool {
                $cooldown = (int) round((time() - (int) strtotime((string) $match['sent_at >= ?'])) / 86400);
                $claims[] = [$match['customer_id = ?'], $match['threshold_percent = ?'], $cooldown];

                return true;
            }
        );

        $this->runCron(SendCreditLimitAlerts::class, $config, [
            'creditLimitCalculator' => $calculator,
            'reminderLogStore' => $logStore,
        ]);

        self::assertSame([[20, 80, 7], [31, 95, 30]], $claims);
    }

    public function testWinBackEmailsGoOnlyWhereTheyAreOn(): void
    {
        $tagManager = $this->createStub(CustomerTagManager::class);
        $tagManager->method('getCustomerIdsWithTag')->willReturn([10, 20, 30]);
        $tagManager->method('getCustomerIdsWithTagFromSet')->willReturn([]);
        $tagManager->method('addTagIfAbsent')->willReturn(true);

        $this->runCron(SendWinBackEmails::class, $this->config('isLifecycleEmailsEnabled'), [
            'customerTagManager' => $tagManager,
        ]);

        self::assertSame(['20@example.com', '30@example.com'], $this->sentTo);
    }

    public function testAtRiskTagKeepsCustomersOfStoresWhereItIsOff(): void
    {
        $config = $this->config('isReorderReminderEnabled', [
            'getReorderAtRiskDriftRatio' => [2 => 0.5, 3 => 0.9],
            'getReorderMaxAgeDays' => [2 => 30, 3 => 0],
        ]);
        $calculator = $this->createStub(ReorderCycleDriftCalculator::class);
        $calculator->method('getAtRiskCustomerIds')->willReturnMap([
            [0.5, 30, [10, 20, 30, 31]],
            [0.9, 0, [10, 31]],
        ]);
        $tagManager = $this->createMock(CustomerTagManager::class);
        $tagManager->method('getCustomerIdsWithTag')->willReturn([11, 30]);
        $tagManager->expects(self::once())->method('syncTagForSet')
            ->with([20, 31, 11], TagReorderCycleAtRiskCustomers::TAG_REORDER_AT_RISK)
            ->willReturn(['tagged' => 2, 'untagged' => [30]]);

        $this->runCron(TagReorderCycleAtRiskCustomers::class, $config, [
            'driftCalculator' => $calculator,
            'storeTagSync' => new StoreTagSync($tagManager, $this->customerStoreFilter()),
        ]);
    }

    /**
     * @param array<string, array<int, int|float>> $values value by store view ID, by getter
     */
    private function config(string $enabledMethod, array $values = []): Config
    {
        $config = $this->createStub(Config::class);
        $config->method($enabledMethod)->willReturnCallback(static fn (?int $storeId): bool => $storeId !== 1);
        foreach ($values as $method => $byStore) {
            $config->method($method)->willReturnCallback(static fn (?int $storeId): int|float => $byStore[$storeId]);
        }

        return $config;
    }

    /**
     * @param class-string $class
     * @param array<string, object> $arguments
     */
    private function runCron(string $class, Config $config, array $arguments): void
    {
        $customers = [];
        foreach ([10, 20, 21, 30, 31] as $customerId) {
            $customer = $this->createStub(CustomerInterface::class);
            $customer->method('getId')->willReturn($customerId);
            $customer->method('getStoreId')->willReturn(intdiv($customerId, 10));
            $customer->method('getFirstname')->willReturn('Jan');
            $customer->method('getEmail')->willReturn($customerId . '@example.com');
            $customers[$customerId] = $customer;
        }
        $customerMapBuilder = $this->createStub(CustomerMapBuilder::class);
        $customerMapBuilder->method('build')->willReturnCallback(
            static fn (array $ids): array => array_intersect_key($customers, array_flip($ids))
        );
        $emailSender = $this->createStub(ReminderEmailSender::class);
        $emailSender->method('send')->willReturnCallback(
            function (string $template, array $vars, string $email): void {
                $this->sentTo[] = $email;
            }
        );
        $logStore = $this->createStub(ReminderLogStore::class);
        $logStore->method('claimAndRun')->willReturnCallback(
            static function (string $table, array $match, array $row, callable $send): bool {
                $send();

                return true;
            }
        );

        $constructor = new \ReflectionMethod($class, '__construct');
        $names = array_map(static fn (\ReflectionParameter $p): string => $p->getName(), $constructor->getParameters());
        $arguments += array_intersect_key([
            'config' => $config,
            'storeSettingGroups' => $this->makeStoreSettingGroups(1, 2, 3),
            'customerStoreFilter' => $this->customerStoreFilter(),
            'customerMapBuilder' => $customerMapBuilder,
            'emailSender' => $emailSender,
            'reminderLogStore' => $logStore,
            'customerStoreResolver' => new CustomerStoreResolver($this->createStub(WebsiteDefaultStores::class)),
        ], array_flip($names));
        $this->buildWithStubs($class, $arguments)->execute();
    }

    private function customerStoreFilter(): CustomerStoreFilter
    {
        $filter = $this->createStub(CustomerStoreFilter::class);
        $filter->method('apply')->willReturnCallback(
            function (Select $select, string $column, ?array $storeIds): void {
                $this->limits[] = [$column, $storeIds];
            }
        );
        $filter->method('keep')->willReturnCallback(
            static fn (array $customerIds, ?array $storeIds): array => array_values(array_filter(
                $customerIds,
                static fn (int $id): bool => $storeIds === null || in_array(intdiv($id, 10), $storeIds, true)
            ))
        );

        return $filter;
    }

    /**
     * @param class-string $collectionClass
     * @param list<string> $dates filled with the dates the filter gets
     * @param class-string $rowClass
     * @param list<int> $maxExtensions filled with the limits an offer is checked against
     */
    private function collection(
        string $collectionClass,
        string $dateFilter,
        array &$dates,
        string $rowClass,
        int $customerId,
        array &$maxExtensions = []
    ): object {
        $row = $this->createStub($rowClass);
        $row->method('getEntityId')->willReturn($customerId);
        $row->method('getCustomerId')->willReturn($customerId);
        if ($rowClass === Offer::class) {
            $row->method('getExpiresAt')->willReturn('2030-01-01');
            $row->method('canSelfExtend')->willReturnCallback(static function (int $max) use (&$maxExtensions): bool {
                $maxExtensions[] = $max;

                return true;
            });
        }
        $collection = $this->createStub($collectionClass);
        $collection->method('getSelect')->willReturn($this->createStub(Select::class));
        $collection->method($dateFilter)->willReturnCallback(
            static function (string $date) use (&$dates, $collection): object {
                $dates[] = $date;

                return $collection;
            }
        );
        $collection->method('getIterator')->willReturn(new \ArrayIterator([$row]));

        return $collection;
    }

    private function inDays(int $days): string
    {
        return date('Y-m-d', (int) strtotime("+{$days} days"));
    }
}
