<?php

namespace App\Modules\ImportExport\Models;

use App\Models\User;
use App\Modules\Access\Concerns\HasOrgScope;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\Company;
use App\Modules\Procurement\Models\Supplier;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class Shipment extends Model
{
    use HasOrgScope, LogsActivity;

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['status'])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }

    protected $fillable = [
        'bl_number', 'supplier_id', 'company_id', 'branch_id',
        'fasah_number', 'status', 'eta_date', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'eta_date' => 'date',
        ];
    }

    /**
     * @return BelongsTo<Supplier, $this>
     */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * @return BelongsTo<Branch, $this>
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return HasMany<Container, $this>
     */
    public function containers(): HasMany
    {
        return $this->hasMany(Container::class);
    }

    /**
     * @return HasMany<ShipmentItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(ShipmentItem::class);
    }

    /**
     * Recompute status from the current state of this shipment's containers
     * and persist it. Call after any container offload change.
     */
    public function refreshStatus(): void
    {
        $containers = $this->containers()->get(['qty_declared', 'qty_offloaded']);

        if ($containers->isEmpty() || $containers->every(fn ($c) => $c->qty_offloaded <= 0)) {
            $status = 'PENDING';
        } elseif ($containers->every(fn ($c) => $c->qty_offloaded >= $c->qty_declared)) {
            $status = 'COMPLETE';
        } else {
            $status = 'PARTIALLY_UNLOADED';
        }

        $this->update(['status' => $status]);
    }
}
