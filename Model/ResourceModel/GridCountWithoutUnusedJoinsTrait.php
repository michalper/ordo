<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\ResourceModel;

use Magento\Framework\DB\Select;

/**
 * For admin grid collections whose display joins can never change the row count: a LEFT JOIN on
 * the joined table's primary key (at most one match per row) only adds columns. Magento's
 * getSelectCountSql() keeps every join anyway, and MySQL does not eliminate unused joins, so the
 * grid's COUNT did one lookup into the joined table per row of the whole table on every page
 * load. This drops each listed join from the COUNT unless a filter references its alias.
 *
 * The using class lists the aliases in $countDroppableJoinAliases. Only list LEFT JOINs that
 * match at most one row - an INNER JOIN or a one-to-many join does change the count.
 */
trait GridCountWithoutUnusedJoinsTrait
{
    /**
     * @return Select
     */
    public function getSelectCountSql()
    {
        $countSelect = parent::getSelectCountSql();

        /** @var string[] $whereParts */
        $whereParts = $countSelect->getPart(Select::WHERE);
        $where = implode(' ', $whereParts);
        /** @var array<string, array<string, mixed>> $from */
        $from = $countSelect->getPart(Select::FROM);

        foreach ($this->countDroppableJoinAliases as $alias) {
            if (!str_contains($where, $alias . '.') && !str_contains($where, '`' . $alias . '`.')) {
                unset($from[$alias]);
            }
        }

        $countSelect->setPart(Select::FROM, $from);

        return $countSelect;
    }
}
