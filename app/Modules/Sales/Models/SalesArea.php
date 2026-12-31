<?php

namespace App\Modules\Sales\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A location of a zone, such as Makkah. Two zones may each have one of the
 * same name, with customers of their own. One taken out of its zone keeps its
 * salesman, customers and history, and waits for another zone.
 */
class SalesArea extends Model
{
    protected $fillable = ['company_name', 'sales_zone_id', 'name'];

    protected static function booted(): void
    {
        static::creating(function (self $area): void {
            $area->company_name ??= $area->zone->company_name;
        });
    }

    public function zoneName(): string
    {
        return $this->zone->name ?? 'No zone';
    }

    /**
     * @return BelongsTo<SalesZone, $this>
     */
    public function zone(): BelongsTo
    {
        return $this->belongsTo(SalesZone::class, 'sales_zone_id');
    }

    /**
     * @return HasMany<SalesAreaAssignment, $this>
     */
    public function assignments(): HasMany
    {
        return $this->hasMany(SalesAreaAssignment::class);
    }

    /**
     * @return HasMany<SalesAreaCustomer, $this>
     */
    public function customers(): HasMany
    {
        return $this->hasMany(SalesAreaCustomer::class);
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopeOfCompany(Builder $query, string $company): void
    {
        $query->where('company_name', $company);
    }
}
