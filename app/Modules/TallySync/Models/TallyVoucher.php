<?php

namespace App\Modules\TallySync\Models;

use Illuminate\Database\Eloquent\Model;

class TallyVoucher extends Model
{
    protected $fillable = [
        'company_name', 'guid', 'alter_id', 'voucher_type', 'voucher_number', 'voucher_date',
        'party_ledger', 'amount_raw', 'amount', 'is_cancelled', 'payload', 'deleted_in_tally', 'synced_at',
    ];

    protected function casts(): array
    {
        return [
            'alter_id' => 'integer',
            'voucher_date' => 'date:Y-m-d',
            'is_cancelled' => 'boolean',
            'payload' => 'array',
            'deleted_in_tally' => 'boolean',
            'synced_at' => 'datetime',
        ];
    }
}
