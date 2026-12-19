<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\ResourceModel\CohortRetention\Grid;

use Magento\Framework\App\ObjectManager;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Data\Collection\Db\FetchStrategyInterface;
use Magento\Framework\Data\Collection\EntityFactoryInterface;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Model\ResourceModel\Db\AbstractDb;
use Magento\Framework\ObjectManagerInterface;
use Ordo\Automation\Model\ResourceModel\CohortRetention\Grid\Collection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Same ObjectManager-singleton-stubbing technique Campaign\Grid\CollectionTest/MessageLog\Grid\
 * CollectionTest already establish for a SearchResult-based grid collection. The rows themselves
 * come from ordo_cohort_retention (CohortRetentionTableBuilderTest, and
 * CohortRetentionGridCollectionTest in Test/Integration against a real database); what this
 * proves is which customer set the grid shows: every customer (acquisition_campaign_id 0) unless
 * the acquisition-campaign filter picks one campaign.
 */
class CollectionTest extends TestCase
{
    /** @var list<array{0: string, 1: mixed}> */
    private array $whereCalls = [];

    /** @var list<string> */
    private array $orderCalls = [];

    protected function tearDown(): void
    {
        ObjectManager::setInstance($this->createStub(ObjectManagerInterface::class));
    }

    private function buildCollection(): Collection
    {
        $select = $this->createStub(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('order')->willReturnCallback(function ($order) use ($select) {
            $this->orderCalls[] = (string) $order;
            return $select;
        });
        $select->method('where')->willReturnCallback(function (string $cond, $value = null) use ($select) {
            // The generic filter passes the already-built condition with no value.
            $this->whereCalls[] = [$cond, $value];
            return $select;
        });

        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->method('quoteIdentifier')->willReturnArgument(0);
        $connection->method('prepareSqlCondition')->willReturn("cohort_month = '2026-01-01'");

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnArgument(0);

        $resourceModel = $this->createStub(AbstractDb::class);
        $resourceModel->method('getConnection')->willReturn($connection);
        $resourceModel->method('getIdFieldName')->willReturn('entity_id');

        $objectManager = $this->createStub(ObjectManagerInterface::class);
        $objectManager->method('get')->willReturn($resourceConnection);
        $objectManager->method('create')->willReturn($resourceModel);
        ObjectManager::setInstance($objectManager);

        $collection = new Collection(
            $this->createStub(EntityFactoryInterface::class),
            $this->createStub(LoggerInterface::class),
            $this->createStub(FetchStrategyInterface::class),
            $this->createStub(ManagerInterface::class),
            'ordo_cohort_retention',
            null,
            'entity_id'
        );
        $collection->getSelect();
        $this->whereCalls = [];

        return $collection;
    }

    /**
     * @return list<array{0: string, 1: mixed}>
     */
    private function renderFilters(Collection $collection): array
    {
        (new \ReflectionMethod($collection, '_renderFilters'))->invoke($collection);

        return $this->whereCalls;
    }

    public function testWithoutTheCampaignFilterTheGridShowsEveryCustomer(): void
    {
        self::assertSame(
            [['main_table.acquisition_campaign_id = ?', 0]],
            $this->renderFilters($this->buildCollection())
        );
    }

    /**
     * @param int|string|array<string, string> $condition
     */
    #[DataProvider('campaignConditions')]
    public function testTheCampaignFilterPicksThatCampaignsCustomerSet(mixed $condition, int $expected): void
    {
        $collection = $this->buildCollection();

        self::assertSame($collection, $collection->addFieldToFilter('acquisition_campaign_id', $condition));
        // Replaces the default set (one condition), not added next to it.
        self::assertSame(
            [['main_table.acquisition_campaign_id = ?', $expected]],
            $this->renderFilters($collection)
        );
    }

    /**
     * @return array<string, array{0: mixed, 1: int}>
     */
    public static function campaignConditions(): array
    {
        return [
            'plain id' => [42, 42],
            'eq condition from the grid' => [['eq' => '42'], 42],
            'other condition key' => [['in' => '7'], 7],
            // An unset/invalid filter value behaves like no filter.
            'zero' => [0, 0],
            'negative' => [-3, 0],
        ];
    }

    public function testANullCampaignConditionIsAnOrdinaryFilterCall(): void
    {
        $collection = $this->buildCollection();
        $collection->addFieldToFilter('acquisition_campaign_id', null);

        self::assertSame(
            [["cohort_month = '2026-01-01'", null], ['main_table.acquisition_campaign_id = ?', 0]],
            $this->renderFilters($collection)
        );
    }

    public function testOtherFieldsUseTheGenericFilter(): void
    {
        $collection = $this->buildCollection();

        self::assertSame($collection, $collection->addFieldToFilter('cohort_month', ['eq' => '2026-01-01']));
        self::assertSame(
            [["cohort_month = '2026-01-01'", null], ['main_table.acquisition_campaign_id = ?', 0]],
            $this->renderFilters($collection)
        );
    }

    public function testRowsWithTheSameSortValueReadInMonthOrderOnce(): void
    {
        $collection = $this->buildCollection();
        $collection->setOrder('cohort_month', 'DESC');
        $render = new \ReflectionMethod($collection, '_renderOrders');

        self::assertSame($collection, $render->invoke($collection));
        $render->invoke($collection);

        self::assertSame(
            ['cohort_month DESC', 'main_table.months_since_first_purchase ASC'],
            $this->orderCalls
        );
    }
}
