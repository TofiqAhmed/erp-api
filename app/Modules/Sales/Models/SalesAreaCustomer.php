<?php

namespace App\Modules\Sales\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The days a customer (a Tally ledger, by its guid) was in a location. One
 * who moves keeps the earlier days where they were.
 */
class SalesAreaCustomer extends Model
{
    protected $fillable = ['sales_area_id', 'tally_guid', 'from_date', 'to_date', 'created_by'];

    protected function casts(): array
    {
        return ['from_date' => 'date:Y-m-d', 'to_date' => 'date:Y-m-d'];
    }

    /**
     * @return BelongsTo<SalesArea, $this>
     */
    public function area(): BelongsTo
    {
        return $this->belongsTo(SalesArea::class, 'sales_area_id');
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopeCurrent(Builder $query): void
    {
        $query->whereNull('to_date');
    }
}
