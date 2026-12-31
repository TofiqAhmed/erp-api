<?php

namespace App\Modules\Sales\Models;

use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The days a location was a salesman's: as its own salesman, or covering for
 * the one who was away.
 */
class SalesAreaAssignment extends Model
{
    protected $fillable = [
        'sales_area_id', 'salesman', 'covers_for', 'from_date', 'to_date', 'notes', 'created_by',
        'cancelled', 'closed_by', 'closed_at',
    ];

    protected function casts(): array
    {
        return [
            'from_date' => 'date:Y-m-d', 'to_date' => 'date:Y-m-d',
            'cancelled' => 'boolean', 'closed_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<SalesArea, $this>
     */
    public function area(): BelongsTo
    {
        return $this->belongsTo(SalesArea::class, 'sales_area_id');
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
     * Those that count, with a day in the period.
     *
     * @param  Builder<self>  $query
     */
    public function scopeDuring(Builder $query, CarbonInterface $from, CarbonInterface $to): void
    {
        $query->where('cancelled', false)
            ->whereDate('from_date', '<=', $to->toDateString())
            ->where(fn (Builder $open) => $open->whereNull('to_date')->orWhereDate('to_date', '>=', $from->toDateString()));
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopeCovers(Builder $query): void
    {
        $query->whereNotNull('covers_for');
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopeRegular(Builder $query): void
    {
        $query->whereNull('covers_for');
    }
}
