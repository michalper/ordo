<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\ResourceModel\MessageLog\Grid;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Data\Collection\Db\FetchStrategyInterface;
use Magento\Framework\Data\Collection\EntityFactoryInterface;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\View\Element\UiComponent\DataProvider\SearchResult;
use Ordo\Automation\Model\ResourceModel\FiltersByColumnExpressionTrait;
use Ordo\Automation\Model\ResourceModel\GridCountWithoutUnusedJoinsTrait;
use Ordo\Automation\Model\ResourceModel\MessageLog as MessageLogResource;
use Psr\Log\LoggerInterface;
use Zend_Db_Expr;

/**
 * Standard admin grid collection — see Model\ResourceModel\Campaign\Grid\Collection for why
 * this is SearchResult-based rather than the plain AbstractCollection the rest of the module
 * uses.
 *
 * Resolves customer_id to a real name/email so the delivery log reads like a support tool a
 * non-technical admin can use, not a raw id dump (ROADMAP.md "Admin UX" Phase 2). customer_id
 * is nullable — a message can be sent to a non-customer contact — so this is a LEFT JOIN.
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
     * main_table (ordo_message_log) and the customer_entity join below have their own
     * entity_id column, so an unqualified WHERE entity_id = ... is rejected by MySQL as
     * ambiguous (error 1052). Same real fatal error, same fix, as
     * Model\ResourceModel\ReorderCycle\Grid\Collection's own $_map - see that class's docblock;
     * the "Delete" mass action (Controller\Adminhtml\MessageLog\MassDelete) hits this the same
     * way via Magento\Ui\Component\MassAction\Filter::getCollection().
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
        $mainTable = 'ordo_message_log',
        $resourceModel = MessageLogResource::class,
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
     * @return array<string, string>
     */
    private function computedColumnExpressions(): array
    {
        return ['customer_name' => self::CUSTOMER_NAME_EXPR];
    }
}
