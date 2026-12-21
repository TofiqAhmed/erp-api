<?php

namespace App\Modules\TallySync\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TallyLedgerPosting extends Model
{
    public $timestamps = false;

    protected $fillable = ['tally_voucher_id', 'company_name', 'ledger_name', 'amount_raw', 'amount'];

    /**
     * @return BelongsTo<TallyVoucher, $this>
     */
    public function voucher(): BelongsTo
    {
        return $this->belongsTo(TallyVoucher::class, 'tally_voucher_id');
    }
}
