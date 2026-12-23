<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\ResourceModel\RevenueAnalytics\Grid;

use Magento\Framework\App\ObjectManager;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Data\Collection\Db\FetchStrategyInterface;
use Magento\Framework\Data\Collection\EntityFactoryInterface;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Model\ResourceModel\Db\AbstractDb;
use Magento\Framework\ObjectManagerInterface;
use Ordo\Automation\Model\ResourceModel\RevenueAnalytics\Grid\Collection;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Same ObjectManager-singleton-stubbing technique MessageLog\Grid\CollectionTest already
 * establishes for a SearchResult-based grid collection.
 */
class CollectionTest extends TestCase
{
    protected function tearDown(): void
    {
        ObjectManager::setInstance($this->createStub(ObjectManagerInterface::class));
    }

    public function testInitSelectExcludesCanceledOrdersAndOnlyJoinsTheBillingAddress(): void
    {
        $mainSelect = $this->createMock(Select::class);
        $mainSelect->method('from')->willReturnSelf();
        $mainSelect->expects(self::once())->method('where')
            ->with('main_table.state != ?', 'canceled')->willReturnSelf();
        $mainSelect->expects(self::once())->method('joinLeft')->with(
            ['billing_address' => 'sales_order_address'],
            'billing_address.parent_id = main_table.entity_id AND billing_address.address_type = \'billing\'',
            ['country_id' => 'billing_address.country_id', 'city' => 'billing_address.city']
        )->willReturnSelf();
        $mainSelect->expects(self::once())->method('columns')
            ->with(['revenue' => 'main_table.base_grand_total'])->willReturnSelf();

        // Only the main select: nothing is grouped over the order history per load any more.
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($mainSelect);

        $this->buildAndConstruct($connection)->getSelect();
    }

    public function testLoadFillsThePerOrderFactsInForTheLoadedPageWithOneBatchedQuery(): void
    {
        $mainSelect = $this->createStub(Select::class);
        $mainSelect->method('from')->willReturnSelf();
        $mainSelect->method('where')->willReturnSelf();
        $mainSelect->method('joinLeft')->willReturnSelf();
        $mainSelect->method('columns')->willReturnSelf();

        $factsSelect = $this->createMock(Select::class);
        $factsSelect->expects(self::once())->method('from')
            ->with(['main_table' => 'sales_order'], ['entity_id'])->willReturnSelf();
        $factColumns = null;
        $factsSelect->expects(self::once())->method('columns')->willReturnCallback(
            function (array $cols) use (&$factColumns, $factsSelect) {
                $factColumns = $cols;
                return $factsSelect;
            }
        );
        $factsSelect->expects(self::once())->method('where')
            ->with('main_table.entity_id IN (?)', ['7', '9'])->willReturnSelf();

        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturnOnConsecutiveCalls($mainSelect, $mainSelect, $factsSelect);
        $connection->method('quoteIdentifier')->willReturnCallback(static fn (string $t) => '`' . $t . '`');
        $connection->expects(self::once())->method('fetchAssoc')->with($factsSelect)->willReturn([
            '7' => ['entity_id' => '7', 'campaign_name' => 'Win-back', 'coupon_campaign_name' => null, 'is_new_customer' => '1'],
        ]);

        $fetchStrategy = $this->createStub(FetchStrategyInterface::class);
        $fetchStrategy->method('fetchAll')->willReturn([
            ['entity_id' => '7', 'revenue' => '10.0000'],
            ['entity_id' => '9', 'revenue' => '20.0000'],
        ]);

        $collection = $this->buildAndConstruct($connection, $fetchStrategy);

        self::assertSame(
            [
                ['entity_id' => '7', 'revenue' => '10.0000', 'campaign_name' => 'Win-back', 'coupon_campaign_name' => null, 'is_new_customer' => '1'],
                // An order the facts query did not return (deleted in between) keeps its own row.
                ['entity_id' => '9', 'revenue' => '20.0000'],
            ],
            $collection->getData()
        );

        self::assertNotNull($factColumns);
        self::assertSame(
            [
                // The lowest campaign_id among the order's outcome log rows.
                'campaign_name' => '(SELECT campaign.name FROM `ordo_campaign` AS campaign WHERE campaign.entity_id ='
                    . ' (SELECT MIN(outcome.campaign_id) FROM `ordo_campaign_outcome_log` AS outcome'
                    . ' WHERE outcome.order_id = main_table.entity_id))',
                'coupon_campaign_name' => '(SELECT coupon_campaign.name FROM `salesrule_coupon` AS generated_coupon'
                    . ' INNER JOIN `ordo_coupon_campaign_log` AS coupon_campaign_log'
                    . ' ON coupon_campaign_log.coupon_id = generated_coupon.coupon_id'
                    . ' INNER JOIN `ordo_campaign` AS coupon_campaign'
                    . ' ON coupon_campaign.entity_id = coupon_campaign_log.campaign_id'
                    . ' WHERE generated_coupon.code = main_table.coupon_code)',
                // A guest order, or no earlier non-canceled order of the same customer.
                'is_new_customer' => 'main_table.customer_id IS NULL OR NOT EXISTS (SELECT 1 FROM `sales_order` AS prior_order'
                    . ' WHERE prior_order.customer_id = main_table.customer_id'
                    . " AND prior_order.state != 'canceled'"
                    . ' AND prior_order.entity_id < main_table.entity_id)',
            ],
            array_map('strval', $factColumns)
        );
        self::assertContainsOnlyInstancesOf(\Zend_Db_Expr::class, $factColumns);
    }

    public function testAnEmptyPageRunsNoFactsQuery(): void
    {
        $mainSelect = $this->createStub(Select::class);
        $mainSelect->method('from')->willReturnSelf();
        $mainSelect->method('where')->willReturnSelf();
        $mainSelect->method('joinLeft')->willReturnSelf();
        $mainSelect->method('columns')->willReturnSelf();

        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($mainSelect);
        $connection->expects(self::never())->method('fetchAssoc');

        $fetchStrategy = $this->createStub(FetchStrategyInterface::class);
        $fetchStrategy->method('fetchAll')->willReturn([]);

        self::assertSame([], $this->buildAndConstruct($connection, $fetchStrategy)->getData());
    }

    public function testCountQueryDropsTheBillingAddressJoinUnlessACountryOrCityFilterUsesIt(): void
    {
        $collection = (new \ReflectionClass(Collection::class))->newInstanceWithoutConstructor();

        self::assertSame(['billing_address'], (fn () => $this->countDroppableJoinAliases)->call($collection));
        self::assertSame(
            ['fields' => ['entity_id' => 'main_table.entity_id', 'country_id' => 'billing_address.country_id', 'city' => 'billing_address.city']],
            (fn () => $this->_map)->call($collection)
        );
    }

    private function buildAndConstruct(
        AdapterInterface $connection,
        ?FetchStrategyInterface $fetchStrategy = null
    ): Collection {
        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(
            static fn ($table) => is_string($table) ? $table : 'sales_order'
        );

        $resourceModel = $this->createStub(AbstractDb::class);
        $resourceModel->method('getConnection')->willReturn($connection);
        $resourceModel->method('getIdFieldName')->willReturn('entity_id');

        $objectManager = $this->createStub(ObjectManagerInterface::class);
        $objectManager->method('get')->willReturn($resourceConnection);
        $objectManager->method('create')->willReturn($resourceModel);
        ObjectManager::setInstance($objectManager);

        return new Collection(
            $this->createStub(EntityFactoryInterface::class),
            $this->createStub(LoggerInterface::class),
            $fetchStrategy ?? $this->createStub(FetchStrategyInterface::class),
            $this->createStub(ManagerInterface::class),
            $resourceConnection
        );
    }
}
