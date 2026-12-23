<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\ResourceModel;

/**
 * FiltersComputedColumnsTrait for the common case: the filter compares the same SQL expression the
 * column is calculated with.
 */
trait FiltersByColumnExpressionTrait
{
    use FiltersComputedColumnsTrait;

    /**
     * @return array<string, string> column => the SQL expression it is calculated with
     */
    abstract private function computedColumnExpressions(): array;

    /**
     * @param string|array<string, mixed> $condition
     */
    private function computedColumnCondition(string $field, string|array $condition): ?string
    {
        $expression = $this->computedColumnExpressions()[$field] ?? null;

        return $expression === null
            ? null
            : $this->getConnection()->prepareSqlCondition($expression, $condition);
    }
}
