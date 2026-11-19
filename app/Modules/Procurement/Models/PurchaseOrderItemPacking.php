<?php

namespace App\Modules\Procurement\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PurchaseOrderItemPacking extends Model
{
    protected $fillable = ['purchase_order_item_id', 'pack_weight_value', 'pack_weight_uom_id', 'pack_count'];

    /**
     * @return BelongsTo<PurchaseOrderItem, $this>
     */
    public function purchaseOrderItem(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrderItem::class);
    }

    /**
     * @return BelongsTo<UnitOfMeasure, $this>
     */
    public function packWeightUom(): BelongsTo
    {
        return $this->belongsTo(UnitOfMeasure::class, 'pack_weight_uom_id');
    }
}
