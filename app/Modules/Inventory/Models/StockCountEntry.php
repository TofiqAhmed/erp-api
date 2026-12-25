<?php

namespace App\Modules\Inventory\Models;

use App\Models\User;
use App\Modules\Procurement\Models\Product;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

/**
 * What one counter found of one item in one round. Several entries of the
 * same item (from different places in the warehouse) add up. `qty` is full
 * units and `pcs` the loose pieces found besides them.
 */
class StockCountEntry extends Model
{
    use LogsActivity;

    protected $fillable = ['stock_count_id', 'round', 'stock_item', 'product_id', 'qty', 'pcs', 'unit', 'note', 'counted_by'];

    protected function casts(): array
    {
        return [
            'round' => 'integer',
            'qty' => 'float',
            'pcs' => 'integer',
        ];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logOnly(['stock_item', 'qty', 'pcs', 'note', 'round'])->logOnlyDirty()->dontSubmitEmptyLogs();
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

    /**
     * @return BelongsTo<User, $this>
     */
    public function counter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'counted_by');
    }
}
