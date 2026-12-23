<?php

namespace App\Modules\TallySync\Services;

use App\Modules\TallySync\Models\TallyMaster;

/**
 * Which voucher types leave the ledgers alone. An order, a goods note or a
 * memorandum names a party and an amount like a bill does, but in Tally it
 * changes nobody's balance.
 */
class TallyVoucherTypes
{
    private const OFF_BOOKS_BASE_TYPES = [
        'Purchase Order', 'Sales Order', 'Job Work In Order', 'Job Work Out Order',
        'Receipt Note', 'Delivery Note', 'Memorandum', 'Reversing Journal',
    ];

    /**
     * The base types and the company's own types made from them.
     *
     * @return list<string>
     */
    public function offBooks(string $company): array
    {
        return TallyMaster::query()
            ->where('company_name', $company)
            ->where('entity', 'voucher_type')
            ->whereIn('parent', self::OFF_BOOKS_BASE_TYPES)
            ->pluck('name')
            ->merge(self::OFF_BOOKS_BASE_TYPES)
            ->unique()
            ->values()
            ->all();
    }
}
