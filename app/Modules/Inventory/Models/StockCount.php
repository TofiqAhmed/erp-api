<?php

namespace App\Modules\Inventory\Models;

use App\Models\User;
use App\Modules\Procurement\Models\ProductCategory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

/**
 * A physical stock count, set against the Tally stock at the end of its count date.
 */
class StockCount extends Model
{
    use LogsActivity;

    public const COUNTING = 'counting';

    public const REVIEW = 'review';

    public const CLOSED = 'closed';

    public const CANCELLED = 'cancelled';

    protected $fillable = [
        'reference', 'title', 'company_name', 'warehouse_id', 'category_id', 'count_date', 'status', 'round',
        'notes', 'created_by', 'closed_by', 'closed_at',
    ];

    protected function casts(): array
    {
        return [
            'count_date' => 'date:Y-m-d',
            'round' => 'integer',
            'closed_at' => 'datetime',
        ];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logOnly(['title', 'count_date', 'status', 'round', 'notes'])->logOnlyDirty()->dontSubmitEmptyLogs();
    }

    public function isCounting(): bool
    {
        return $this->status === self::COUNTING;
    }

    public function isFinished(): bool
    {
        return in_array($this->status, [self::CLOSED, self::CANCELLED], true);
    }

    /**
     * @return BelongsTo<Warehouse, $this>
     */
    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    /**
     * @return BelongsTo<ProductCategory, $this>
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(ProductCategory::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function closer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    /**
     * @return HasMany<StockCountItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(StockCountItem::class);
    }

    /**
     * @return HasMany<StockCountEntry, $this>
     */
    public function entries(): HasMany
    {
        return $this->hasMany(StockCountEntry::class);
    }
}
