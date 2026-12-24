<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\ResourceModel\OrderApproval\Grid;

use Magento\Framework\View\Element\UiComponent\DataProvider\SearchResult;
use Ordo\Automation\Model\ResourceModel\FiltersByColumnExpressionTrait;
use Ordo\Automation\Model\ResourceModel\GridCountWithoutUnusedJoinsTrait;
use Ordo\Automation\Setup\Patch\Data\AddPendingApprovalOrderStatus;
use Zend_Db_Expr;

/**
 * Canceling a held order or changing its status in the admin leaves its approval row pending,
 * although there is nothing left to approve and its links only end in an error. The grid therefore
 * looks at the order itself. Nothing is written to the approval: the order can come back, for
 * example after it was put on hold.
 */
class Collection extends SearchResult
{
    use FiltersByColumnExpressionTrait;
    use GridCountWithoutUnusedJoinsTrait;

    public const string STATUS_NO_LONGER_WAITING = 'no_longer_waiting';

    /** An order on hold still waits: it gets its earlier status back when it is released. */
    private const string STATUS_EXPR = "IF(main_table.status = 'pending'"
        . " AND NOT (IF(held_order.state = 'holded', held_order.hold_before_status, held_order.status)"
        . " <=> '" . AddPendingApprovalOrderStatus::STATUS_PENDING_APPROVAL
        . "'), 'no_longer_waiting', main_table.status)";

    /**
     * At most one order per approval, so the grid's COUNT needs it only for the status filter.
     *
     * @var string[]
     */
    private array $countDroppableJoinAliases = ['held_order'];

    /**
     * sales_order has columns with the same names. The status entry is used for sorting; its filter
     * goes through computedColumnExpressions().
     *
     * @var array<string, array<string, string>>
     */
    protected $_map = ['fields' => [
        'entity_id' => 'main_table.entity_id',
        'created_at' => 'main_table.created_at',
        'status' => self::STATUS_EXPR,
    ]];

    protected function _initSelect(): void
    {
        parent::_initSelect();

        $this->getSelect()->joinLeft(
            ['held_order' => $this->getTable('sales_order')],
            'held_order.entity_id = main_table.order_id',
            ['status' => new Zend_Db_Expr(self::STATUS_EXPR)]
        );
    }

    /**
     * @return array<string, string>
     */
    private function computedColumnExpressions(): array
    {
        return ['status' => self::STATUS_EXPR];
    }
}
