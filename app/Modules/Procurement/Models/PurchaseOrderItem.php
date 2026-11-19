<?php

namespace App\Modules\Procurement\Models;

use App\Modules\Organization\Models\Currency;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PurchaseOrderItem extends Model
{
    protected $fillable = [
        'purchase_order_id', 'product_id', 'description', 'qty', 'uom_id',
        'price_per_unit', 'price_basis', 'currency_id', 'line_amount', 'packing_description',
    ];

    protected function casts(): array
    {
        return [
            'qty' => 'decimal:3',
            'price_per_unit' => 'decimal:4',
            'line_amount' => 'decimal:2',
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
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * @return BelongsTo<UnitOfMeasure, $this>
     */
    public function uom(): BelongsTo
    {
        return $this->belongsTo(UnitOfMeasure::class, 'uom_id');
    }

    /**
     * @return BelongsTo<Currency, $this>
     */
    public function currency(): BelongsTo
    {
        return $this->belongsTo(Currency::class);
    }

    /**
     * @return HasMany<PurchaseOrderItemPacking, $this>
     */
    public function packings(): HasMany
    {
        return $this->hasMany(PurchaseOrderItemPacking::class);
    }
}
