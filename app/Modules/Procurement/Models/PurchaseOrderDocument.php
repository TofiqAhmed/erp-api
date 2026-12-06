<?php

namespace App\Modules\Procurement\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PurchaseOrderDocument extends Model
{
    public const CATEGORIES = ['PROFORMA', 'BAYAN', 'SHIPMENT', 'LAB_REPORT', 'OTHER'];

    protected $fillable = ['purchase_order_id', 'category', 'original_name', 'path', 'mime_type', 'size', 'uploaded_by'];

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
    public function uploadedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }
}
