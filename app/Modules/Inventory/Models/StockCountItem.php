<?php

namespace App\Modules\Inventory\Models;

use App\Modules\Procurement\Models\Product;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An item of a count that was asked to be counted again, or, once the count
 * closes, the result kept for it.
 */
class StockCountItem extends Model
{
    protected $fillable = [
        'stock_count_id', 'stock_item', 'product_id', 'recount_round', 'system_qty', 'counted_qty', 'difference', 'unit_cost', 'unit', 'pcs_per_unit',
    ];

    protected function casts(): array
    {
        return [
            'recount_round' => 'integer',
            'system_qty' => 'float',
            'counted_qty' => 'float',
            'difference' => 'float',
            'unit_cost' => 'float',
            'pcs_per_unit' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<StockCount, $this>
     */
    public function stockCount(): BelongsTo
    {
        return $this->belongsTo(StockCount::class);
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
