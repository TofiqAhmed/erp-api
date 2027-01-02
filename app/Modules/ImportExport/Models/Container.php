<?php

namespace App\Modules\ImportExport\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Container extends Model
{
    protected $fillable = ['shipment_id', 'container_number', 'qty_declared', 'qty_offloaded', 'unloaded_at', 'unloaded_by', 'remarks'];

    protected function casts(): array
    {
        return [
            'qty_declared' => 'decimal:3',
            'qty_offloaded' => 'decimal:3',
            'unloaded_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Shipment, $this>
     */
    public function shipment(): BelongsTo
    {
        return $this->belongsTo(Shipment::class);
    }

    /**
     * @return HasMany<ContainerItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(ContainerItem::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function unloadedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'unloaded_by');
    }

    /**
     * Older containers have a quantity only; of one that came empty, only the date tells.
     */
    public function isOffloaded(): bool
    {
        return $this->unloaded_at !== null || $this->qty_offloaded > 0;
    }

    /**
     * Matches the Excel sheet's "Balance = No of Container − Off Load".
     */
    protected function balance(): Attribute
    {
        return Attribute::get(fn () => $this->qty_declared - $this->qty_offloaded);
    }

    /**
     * EXCESS when more was received than declared, distinct from an exact
     * COMPLETE match — both count as "done" for the shipment overall, but
     * EXCESS flags it for review.
     */
    protected function status(): Attribute
    {
        return Attribute::get(function () {
            if ($this->qty_offloaded > $this->qty_declared) {
                return 'EXCESS';
            }

            if ($this->qty_offloaded >= $this->qty_declared && $this->qty_offloaded > 0) {
                return 'COMPLETE';
            }

            return $this->qty_offloaded > 0 ? 'PARTIAL' : 'PENDING';
        });
    }
}
