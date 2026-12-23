<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\ResourceModel\ReorderCycle\Grid;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Data\Collection\Db\FetchStrategyInterface;
use Magento\Framework\Data\Collection\EntityFactoryInterface;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\View\Element\UiComponent\DataProvider\SearchResult;
use Ordo\Automation\Model\ResourceModel\FiltersByColumnExpressionTrait;
use Ordo\Automation\Model\ResourceModel\GridCountWithoutUnusedJoinsTrait;
use Ordo\Automation\Model\ResourceModel\ReorderCycle as ReorderCycleResource;
use Psr\Log\LoggerInterface;
use Zend_Db_Expr;

/**
 * SearchResult takes its table/resource model via constructor arguments (wired in
 * etc/di.xml), not via _init() in _construct() — see Campaign\Grid\Collection.
 *
 * Turns the raw customer_id/SKU diagnostic dump into a real report (ROADMAP.md "Admin UX"
 * Phase 2): resolves the customer's name/email and the product's name — the latter from
 * sales_order_item.name (the item name actually recorded on past orders), not an EAV join,
 * since that's already denormalized and always available — plus whether a reorder reminder
 * for this cycle actually led to a reorder, sourced from ordo_reorder_reminder_log's own
 * "reacted" flag (the same table SendReorderReminders already writes to record exactly this).
 */
class Collection extends SearchResult
{
    use FiltersByColumnExpressionTrait;
    use GridCountWithoutUnusedJoinsTrait;

    /**
     * The customer join only adds the name/email columns (LEFT JOIN on the customer primary
     * key), so the grid's COUNT skips it unless a customer filter is applied.
     *
     * @var string[]
     */
    private array $countDroppableJoinAliases = ['customer'];

    /**
     * Disambiguates "entity_id" for addFieldToFilter()/addFieldToSelect() callers - both
     * main_table (ordo_reorder_cycle) and the customer_entity join below have their own
     * entity_id column, so an unqualified WHERE entity_id = ... is rejected by MySQL as
     * ambiguous (error 1052). Found via a real fatal error: the "Delete" mass action
     * (Controller\Adminhtml\ReorderCycle\MassDelete) applies exactly such an unqualified filter
     * through Magento\Ui\Component\MassAction\Filter::getCollection(), which has no way to know
     * this collection joins another entity_id-bearing table.
     *
     * @var array<string, array<string, string>>
     */
    protected $_map = ['fields' => [
        'entity_id' => 'main_table.entity_id',
        'updated_at' => 'main_table.updated_at',
        'customer_email' => 'customer.email',
    ]];

    private const string CUSTOMER_NAME_EXPR = "CONCAT(customer.firstname, ' ', customer.lastname)";

    public function __construct(
        EntityFactoryInterface $entityFactory,
        LoggerInterface $logger,
        FetchStrategyInterface $fetchStrategy,
        ManagerInterface $eventManager,
        private readonly ResourceConnection $resourceConnection,
        $mainTable = 'ordo_reorder_cycle',
        $resourceModel = ReorderCycleResource::class,
        $identifierName = 'entity_id',
        $connectionName = null
    ) {
        parent::__construct(
            $entityFactory,
            $logger,
            $fetchStrategy,
            $eventManager,
            $mainTable,
            $resourceModel,
            $identifierName,
            $connectionName
        );
    }

    protected function _initSelect(): void
    {
        parent::_initSelect();

        $this->getSelect()->joinLeft(
            ['customer' => $this->resourceConnection->getTableName('customer_entity')],
            'customer.entity_id = main_table.customer_id',
            [
                'customer_name' => new Zend_Db_Expr(self::CUSTOMER_NAME_EXPR),
                'customer_email' => 'customer.email',
            ]
        );
    }

    /**
     * Product name and reminder outcome only for the rows on the page being shown. Both used to
     * be joined as subqueries that grouped the whole sales_order_item table and the whole
     * reminder log on every grid load (and again in its COUNT) - about 27 seconds per page on a
     * store with 1.5M order items. Two small queries for the page's SKUs and ids instead.
     */
    protected function _afterLoad()
    {
        parent::_afterLoad();

        /** @var array<int, array{entity_id: numeric-string, sku: string}> $rows */
        $rows = [];
        foreach ($this->_items as $key => $item) {
            /** @var array{entity_id: numeric-string, sku: string} $row */
            $row = $item->getData();
            $rows[$key] = $row;
        }

        if ($rows === []) {
            return $this;
        }

        $productNames = $this->fetchProductNames(array_values(array_unique(array_column($rows, 'sku'))));
        $reminderStats = $this->fetchReminderStats(
            array_map(static fn (array $row): int => (int) $row['entity_id'], array_values($rows))
        );

        foreach ($this->_items as $key => $item) {
            $stats = $reminderStats[(int) $rows[$key]['entity_id']] ?? null;
            $item->addData([
                'product_name' => $productNames[$rows[$key]['sku']] ?? null,
                'reminders_sent' => $stats['reminders_sent'] ?? '0',
                'last_reminder_sent_at' => $stats['last_reminder_sent_at'] ?? null,
                'reordered' => ($stats['reordered'] ?? '0') === '1' ? 'Yes' : 'No',
            ]);
        }

        return $this;
    }

    /**
     * The item name recorded on the newest order line of each SKU (sales_order_item.name), not an
     * EAV lookup, so a product deleted since still shows its name. The newest line per SKU comes
     * from the SALES_ORDER_ITEM_SKU index alone and only those lines are read, so the cost does not
     * grow with how often a product was sold.
     *
     * @param string[] $skus
     * @return array<string, string>
     */
    private function fetchProductNames(array $skus): array
    {
        $connection = $this->resourceConnection->getConnection();
        $itemTable = $this->resourceConnection->getTableName('sales_order_item');

        $newestLines = $connection->select()
            ->from($itemTable, ['item_id' => new Zend_Db_Expr('MAX(item_id)')])
            ->where('sku IN (?)', $skus)
            ->group('sku');

        /** @var array<string, string> $names */
        $names = $connection->fetchPairs(
            $connection->select()
                ->from(['item' => $itemTable], ['sku', 'name'])
                ->join(['newest' => $newestLines], 'newest.item_id = item.item_id', [])
        );

        return $names;
    }

    /**
     * Served by the index behind the reminder log's reorder_cycle_id foreign key.
     *
     * @param int[] $cycleIds
     * @return array<int, array{reminders_sent: string, last_reminder_sent_at: string|null, reordered: string}>
     */
    private function fetchReminderStats(array $cycleIds): array
    {
        $connection = $this->resourceConnection->getConnection();

        /**
         * @var array<int, array{
         *     reminders_sent: string,
         *     last_reminder_sent_at: string|null,
         *     reordered: string
         * }> $stats
         */
        $stats = $connection->fetchAssoc(
            $connection->select()
                ->from(
                    $this->resourceConnection->getTableName('ordo_reorder_reminder_log'),
                    [
                        'reorder_cycle_id',
                        'reminders_sent' => new Zend_Db_Expr('COUNT(*)'),
                        'last_reminder_sent_at' => new Zend_Db_Expr('MAX(sent_at)'),
                        'reordered' => new Zend_Db_Expr('MAX(reacted)'),
                    ]
                )
                ->where('reorder_cycle_id IN (?)', $cycleIds)
                ->group('reorder_cycle_id')
        );

        return $stats;
    }

    /**
     * @return array<string, string>
     */
    private function computedColumnExpressions(): array
    {
        return ['customer_name' => self::CUSTOMER_NAME_EXPR];
    }
}
