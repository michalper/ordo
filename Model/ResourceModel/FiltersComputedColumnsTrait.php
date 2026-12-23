<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\ResourceModel;

use Magento\Framework\DB\Select;

/**
 * For admin grid collections with columns calculated in the SELECT list (a CONCAT, a rate, a
 * COALESCE): MySQL can't use such an alias in WHERE ("Unknown column", error 1054), and $_map
 * quotes its value as a column name, which breaks an expression. The using class lists the
 * expressions behind those columns; everything else is filtered the normal way.
 */
trait FiltersComputedColumnsTrait
{
    /**
     * @param string|array<int|string, mixed> $field
     * @param string|array<string, mixed>|null $condition a number works too, despite Magento's own PHPDoc
     * @return $this
     */
    public function addFieldToFilter($field, $condition = null)
    {
        $where = is_string($field) && $condition !== null
            ? $this->computedColumnCondition($field, is_array($condition) ? $condition : (string) $condition)
            : null;
        if ($where === null) {
            return parent::addFieldToFilter($field, $condition);
        }

        $this->getSelect()->where($where, null, Select::TYPE_CONDITION);

        return $this;
    }

    /**
     * The WHERE condition of a calculated column, null for a plain one. A class overrides this when
     * filtering by the expression itself would be wrong or slow.
     *
     * @param string|array<string, mixed> $condition
     */
    private function computedColumnCondition(string $field, string|array $condition): ?string
    {
        $expression = $this->computedColumnExpressions()[$field] ?? null;

        return $expression === null
            ? null
            : $this->getConnection()->prepareSqlCondition($expression, $condition);
    }

    /**
     * @return array<string, string> column => the SQL expression it is calculated with
     */
    private function computedColumnExpressions(): array
    {
        return [];
    }
}
