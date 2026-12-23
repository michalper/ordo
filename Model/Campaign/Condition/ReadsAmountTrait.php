<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Campaign\Condition;

/**
 * Reads an amount as shop owners type it: "500", "500.00", "500,00", "1 000" or "1 000,50".
 */
trait ReadsAmountTrait
{
    /**
     * @return float|null null when it is not a clear number. "1,000" is one of those: it could be one or a thousand.
     */
    private function readAmount(mixed $amount): ?float
    {
        // \h also covers the non-breaking spaces that come with an amount copied from a page or a spreadsheet.
        if (is_string($amount) && preg_match('/^\h*(\d+|\d{1,3}(\h\d{3})+)([.,]\d{1,2})?\h*$/u', $amount) === 1) {
            $amount = str_replace(',', '.', (string) preg_replace('/\h/u', '', $amount));
        }

        return is_numeric($amount) ? (float) $amount : null;
    }
}
