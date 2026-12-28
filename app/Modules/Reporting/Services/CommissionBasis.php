<?php

namespace App\Modules\Reporting\Services;

/**
 * What a salesman's commission is a percentage of: the money the salesman
 * collected, less the VAT included in it.
 */
class CommissionBasis
{
    /**
     * As the accountant totals it from Tally: a bank receipt at all the
     * customer was credited with, a cash one less its discount. The halalas
     * rounded off either way do not count.
     *
     * @param  array{mode: string, credited: float, discount: float, rounded_off: float}  $receipt
     */
    public static function collected(array $receipt): float
    {
        return $receipt['credited'] - ($receipt['mode'] === 'cash' ? $receipt['discount'] - $receipt['rounded_off'] : 0);
    }

    public static function withoutVat(float $collected): float
    {
        return $collected * 100 / (100 + config('sales_sheet.commission.vat_percent'));
    }
}
