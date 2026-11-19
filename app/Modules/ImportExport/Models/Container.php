<?php

namespace App\Modules\ImportExport\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Container extends Model
{
    protected $fillable = ['shipment_id', 'container_number', 'qty_declared', 'qty_offloaded', 'unloaded_at', 'unloaded_by'];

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
     * @return BelongsTo<User, $this>
     */
    public function unloadedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'unloaded_by');
    }

    /**
     * Matches the Excel sheet's "Balance = No of Container − Off Load".
     */
    protected function balance(): Attribute
    {
        return Attribute::get(fn () => $this->qty_declared - $this->qty_offloaded);
    }

    protected function status(): Attribute
    {
        return Attribute::get(fn () => $this->qty_offloaded >= $this->qty_declared ? 'COMPLETE' : ($this->qty_offloaded > 0 ? 'PARTIAL' : 'PENDING'));
    }
}
