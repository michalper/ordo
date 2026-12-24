<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\ResourceModel;

use Magento\Framework\App\ObjectManager;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Data\Collection\Db\FetchStrategyInterface;
use Magento\Framework\Data\Collection\EntityFactoryInterface;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Model\ResourceModel\Db\AbstractDb;
use Magento\Framework\ObjectManagerInterface;
use Magento\Framework\View\Element\UiComponent\DataProvider\SearchResult;
use Ordo\Automation\Model\ResourceModel\Anomaly\AnomalyAlert\Grid\Collection as AnomalyAlertCollection;
use Ordo\Automation\Model\ResourceModel\Campaign\Grid\Collection as CampaignCollection;
use Ordo\Automation\Model\ResourceModel\CampaignComparison\Grid\Collection as CampaignComparisonCollection;
use Ordo\Automation\Model\ResourceModel\ConversationMessage\Grid\Collection as ConversationMessageCollection;
use Ordo\Automation\Model\ResourceModel\FunnelReport\Grid\Collection as FunnelReportCollection;
use Ordo\Automation\Model\ResourceModel\MessageLog\Grid\Collection as MessageLogCollection;
use Ordo\Automation\Model\ResourceModel\OrderApproval\Grid\Collection as OrderApprovalCollection;
use Ordo\Automation\Model\ResourceModel\ProductPerformance\Grid\Collection as ProductPerformanceCollection;
use Ordo\Automation\Model\ResourceModel\ReorderCycle\Grid\Collection as ReorderCycleCollection;
use Ordo\Automation\Model\ResourceModel\RevenueAnalytics\Grid\Collection as RevenueAnalyticsCollection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Which SQL each grid filter compares when the column is joined or calculated.
 * Test/Integration/EveryGridFilterWorksTest runs every filter against a real database.
 */
class GridFilterColumnsTest extends TestCase
{
    /** @var list<string> */
    private array $where = [];

    protected function tearDown(): void
    {
        ObjectManager::setInstance($this->createStub(ObjectManagerInterface::class));
    }

    /**
     * @param class-string<SearchResult> $class
     */
    #[DataProvider('filters')]
    public function testFilterComparesTheRightSql(string $class, string $field, string $expected): void
    {
        $collection = $this->collection($class);
        $this->where = [];

        self::assertSame($collection, $collection->addFieldToFilter($field, ['eq' => 'x']));
        self::assertSame([$expected], $this->where);
    }

    public function testAPlainNumberIsAcceptedAsTheCondition(): void
    {
        $collection = $this->collection(ReorderCycleCollection::class);
        $this->where = [];

        $collection->addFieldToFilter('entity_id', 7);
        $collection->addFieldToFilter('customer_name', 7);

        self::assertSame([
            "main_table.entity_id = '7'",
            "CONCAT(customer.firstname, ' ', customer.lastname) = '7'",
        ], $this->where);
    }

    /**
     * @return iterable<string, array{class-string<SearchResult>, string, string}>
     */
    public static function filters(): iterable
    {
        $name = "CONCAT(customer.firstname, ' ', customer.lastname)";
        $columns = [
            [AnomalyAlertCollection::class, 'entity_id', 'main_table.entity_id'],
            [AnomalyAlertCollection::class, 'campaign_name', 'campaign.name'],
            [ProductPerformanceCollection::class, 'entity_id', 'main_table.entity_id'],
            [ProductPerformanceCollection::class, 'sku', 'main_table.sku'],
            [ConversationMessageCollection::class, 'entity_id', 'main_table.entity_id'],
            [ConversationMessageCollection::class, 'customer_email', 'customer.email'],
            [ConversationMessageCollection::class, 'customer_name', $name],
            [MessageLogCollection::class, 'updated_at', 'main_table.updated_at'],
            [MessageLogCollection::class, 'customer_name', $name],
            [ReorderCycleCollection::class, 'updated_at', 'main_table.updated_at'],
            [ReorderCycleCollection::class, 'customer_email', 'customer.email'],
            [ReorderCycleCollection::class, 'customer_name', $name],
            [CampaignComparisonCollection::class, 'sent', 'COALESCE(stats.sent, 0)'],
            [CampaignComparisonCollection::class, 'converted', 'COALESCE(stats.converted, 0)'],
            [CampaignComparisonCollection::class, 'revenue', 'COALESCE(stats.revenue, 0)'],
            [
                CampaignComparisonCollection::class,
                'conversion_rate',
                'CASE WHEN COALESCE(stats.sent, 0) > 0'
                . ' THEN ROUND((stats.converted / stats.sent) * 100, 1) ELSE 0 END',
            ],
            [CampaignComparisonCollection::class, 'name', 'name'],
            [
                FunnelReportCollection::class,
                'cart_add_drop_off_rate',
                'ROUND((1 - (main_table.cart_add_visitors / NULLIF(main_table.product_view_visitors, 0))) * 100, 1)',
            ],
            [CampaignCollection::class, 'name', 'name'],
            [OrderApprovalCollection::class, 'entity_id', 'main_table.entity_id'],
            [OrderApprovalCollection::class, 'created_at', 'main_table.created_at'],
            [
                OrderApprovalCollection::class,
                'status',
                "IF(main_table.status = 'pending' AND NOT (IF(held_order.state = 'holded',"
                . " held_order.hold_before_status, held_order.status) <=> 'ordo_pending_approval'),"
                . " 'no_longer_waiting', main_table.status)",
            ],
            [RevenueAnalyticsCollection::class, 'entity_id', 'main_table.entity_id'],
            [RevenueAnalyticsCollection::class, 'city', 'billing_address.city'],
        ];
        foreach ($columns as [$class, $field, $sql]) {
            yield $class . ' ' . $field => [$class, $field, $sql . " = 'x'"];
        }

        yield 'campaign triggers' => [
            CampaignCollection::class,
            'triggers',
            "main_table.entity_id IN (SELECT from ordo_campaign_trigger where trigger_event = 'x')",
        ];
        yield 'revenue campaign' => [
            RevenueAnalyticsCollection::class,
            'campaign_name',
            'main_table.entity_id IN (SELECT matching.order_id FROM (SELECT DISTINCT outcome.order_id'
            . ' FROM ordo_campaign_outcome_log AS outcome'
            . ' INNER JOIN ordo_campaign AS campaign ON campaign.entity_id = outcome.campaign_id'
            . " WHERE outcome.order_id IS NOT NULL AND campaign.name = 'x'"
            . ' AND NOT EXISTS (SELECT 1 FROM ordo_campaign_outcome_log AS lower_outcome'
            . ' WHERE lower_outcome.order_id = outcome.order_id'
            . ' AND lower_outcome.campaign_id < outcome.campaign_id)) AS matching)',
        ];
        yield 'revenue coupon campaign' => [
            RevenueAnalyticsCollection::class,
            'coupon_campaign_name',
            'main_table.coupon_code IN (SELECT generated_coupon.code FROM salesrule_coupon AS generated_coupon'
            . ' INNER JOIN ordo_coupon_campaign_log AS coupon_campaign_log'
            . ' ON coupon_campaign_log.coupon_id = generated_coupon.coupon_id'
            . ' INNER JOIN ordo_campaign AS coupon_campaign'
            . ' ON coupon_campaign.entity_id = coupon_campaign_log.campaign_id'
            . " WHERE coupon_campaign.name = 'x')",
        ];
        yield 'revenue new customer' => [
            RevenueAnalyticsCollection::class,
            'is_new_customer',
            '(main_table.customer_id IS NULL OR main_table.entity_id IN (SELECT first_order.entity_id'
            . ' FROM (SELECT MIN(customer_order.entity_id) AS entity_id FROM sales_order AS customer_order'
            . " WHERE customer_order.customer_id IS NOT NULL AND customer_order.state != 'canceled'"
            . " GROUP BY customer_order.customer_id) AS first_order)) = 'x'",
        ];
    }

    /**
     * @param class-string<SearchResult> $class
     */
    private function collection(string $class): SearchResult
    {
        $connection = $this->createStub(AdapterInterface::class);
        $gridSelect = $this->gridSelect();
        $subSelect = $this->subSelect();
        // Once the collection is built, a new select is a filter's subquery.
        $built = false;
        $connection->method('select')->willReturnCallback(
            static function () use (&$built, $gridSelect, $subSelect): Select {
                return $built ? $subSelect : $gridSelect;
            }
        );
        $connection->method('quoteIdentifier')->willReturnCallback(
            static fn (mixed $name): string => is_string($name) ? $name : ''
        );
        $connection->method('prepareSqlCondition')->willReturnCallback(
            static function (string $field, mixed $condition): string {
                $value = is_array($condition) ? $condition['eq'] ?? null : $condition;

                return $field . " = '" . (is_scalar($value) ? $value : '') . "'";
            }
        );

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnArgument(0);
        $resourceModel = $this->createStub(AbstractDb::class);
        $resourceModel->method('getConnection')->willReturn($connection);
        $resourceModel->method('getIdFieldName')->willReturn('entity_id');
        $resourceModel->method('getTable')->willReturnArgument(0);

        $objectManager = $this->createStub(ObjectManagerInterface::class);
        $objectManager->method('get')->willReturn($resourceConnection);
        $objectManager->method('create')->willReturn($resourceModel);
        ObjectManager::setInstance($objectManager);

        $dependencies = [
            $this->createStub(EntityFactoryInterface::class),
            $this->createStub(LoggerInterface::class),
            $this->createStub(FetchStrategyInterface::class),
            $this->createStub(ManagerInterface::class),
        ];
        $withoutConnection = in_array(
            $class,
            [CampaignCollection::class, FunnelReportCollection::class, OrderApprovalCollection::class],
            true
        );
        $collection = new $class(
            ...$dependencies,
            ...($withoutConnection ? ['main', AbstractDb::class] : [$resourceConnection])
        );
        $collection->getSelect();
        $built = true;

        return $collection;
    }

    private function gridSelect(): Select
    {
        $select = $this->createStub(Select::class);
        foreach (['from', 'joinLeft', 'columns', 'group'] as $method) {
            $select->method($method)->willReturnSelf();
        }
        $select->method('where')->willReturnCallback(function (string $where) use ($select): Select {
            $this->where[] = $where;

            return $select;
        });

        return $select;
    }

    private function subSelect(): Select
    {
        $sql = 'SELECT';
        $select = $this->createStub(Select::class);
        foreach (['from', 'where'] as $method) {
            $select->method($method)->willReturnCallback(
                static function (string $argument) use (&$sql, $select, $method): Select {
                    $sql .= ' ' . $method . ' ' . $argument;

                    return $select;
                }
            );
        }
        $select->method('assemble')->willReturnCallback(static function () use (&$sql): string {
            return $sql;
        });

        return $select;
    }
}
