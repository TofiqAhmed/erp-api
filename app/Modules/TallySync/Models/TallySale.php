<?php

namespace App\Modules\TallySync\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TallySale extends Model
{
    public const KIND_SALE = 'sale';

    public const KIND_RETURN = 'return';

    /**
     * The Tally base type each kind is made from.
     *
     * @var array<string, string>
     */
    public const BASE_TYPES = [self::KIND_SALE => 'Sales', self::KIND_RETURN => 'Credit Note'];

    public $timestamps = false;

    protected $fillable = [
        'tally_voucher_id', 'company_name', 'voucher_date', 'voucher_type', 'kind', 'voucher_number',
        'party', 'party_ledger', 'amount', 'vat', 'items',
    ];

    protected function casts(): array
    {
        return [
            'voucher_date' => 'date:Y-m-d',
            'amount' => 'decimal:4',
            'vat' => 'decimal:4',
            'items' => 'integer',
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
