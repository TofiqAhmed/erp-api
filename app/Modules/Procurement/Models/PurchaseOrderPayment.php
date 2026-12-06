<?php

namespace App\Modules\Procurement\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PurchaseOrderPayment extends Model
{
    /**
     * Preset reasons offered when recording a payment. OTHER means the
     * reason text was typed in by hand.
     */
    public const REASON_TYPES = ['ADVANCE', 'ETA', 'PARTIAL', 'BALANCE', 'OTHER'];

    protected $fillable = ['purchase_order_id', 'amount', 'payment_date', 'reason_type', 'reason', 'reference', 'notes', 'created_by'];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'payment_date' => 'date',
        ];
    }

    /**
     * @return BelongsTo<PurchaseOrder, $this>
     */
    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
