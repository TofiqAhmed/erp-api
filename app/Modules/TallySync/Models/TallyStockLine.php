<?php

namespace App\Modules\TallySync\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TallyStockLine extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'tally_voucher_id', 'company_name', 'voucher_date', 'voucher_type', 'base_type', 'stock_item',
        'godown', 'qty', 'unit', 'rate', 'amount', 'landed_cost', 'is_physical_count',
    ];

    protected function casts(): array
    {
        return [
            'voucher_date' => 'date:Y-m-d',
            'qty' => 'decimal:4',
            'rate' => 'decimal:4',
            'amount' => 'decimal:4',
            'landed_cost' => 'decimal:4',
            'is_physical_count' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<TallyVoucher, $this>
     */
    public function voucher(): BelongsTo
    {
        return $this->belongsTo(TallyVoucher::class, 'tally_voucher_id');
    }
}
